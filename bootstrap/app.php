<?php

use App\Http\Middleware\ConfineCountingCodeSession;
use App\Http\Middleware\EnsureDeviceToken;
use App\Http\Middleware\TrackAffiliateEngagement;
use App\Http\Responses\LoginResponse;
use App\Jobs\ClearAffiliateHoldsJob;
use App\Jobs\DemoteInactiveAffiliatesJob;
use App\Jobs\ReleaseStaleReservationsJob;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Session\TokenMismatchException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // A counter whose session has ended goes back to the shop's QR sign-in
        // (remembered in a cookie the app itself set), not to the staff login.
        $middleware->redirectGuestsTo(function (Request $request) {
            $join = $request->is('stock-take/*') ? (string) $request->cookie('stock_take_join') : '';

            return $join !== '' && str_starts_with($join, url('/stock-take/')) ? $join : route('login');
        });
        $middleware->redirectUsersTo(fn (Request $request) => LoginResponse::resolveDashboardUrl($request->user() ?? auth()->user()));

        // No statefulApi(): the only API is the till's, and it authenticates
        // by bearer token alone (see config/sanctum.php 'guard'). Starting the
        // panel's session on those requests is what let a panel login stand in
        // for the cashier.

        // Appended so it runs after the session is started and sees the final
        // response — it counts pages a referred visitor actually landed on,
        // which is what the engaged-visit reward is paid against.
        $middleware->web(append: [TrackAffiliateEngagement::class]);

        // Gives an anonymous visitor a stable identity so a guest can like a
        // feed post. Appended for the same reason as above — it needs the
        // session started and the final response to set its cookie on.
        $middleware->web(append: [EnsureDeviceToken::class]);

        // A session started with a counting code opens only Stock Take. Also
        // on each Filament panel's own middleware list.
        $middleware->web(append: [ConfineCountingCodeSession::class]);

        // Paystack's webhook carries no session or token; it is authenticated by
        // its HMAC signature header (PaystackWebhookController).
        $middleware->validateCsrfTokens(except: ['paystack/webhook']);
    })
    ->withSchedule(function (Schedule $schedule): void {
        // This host doesn't allow a persistent `queue:work` daemon, so nothing
        // else drains the jobs table — a job dispatched from a request (e.g.
        // SendMetaConversionEventJob at checkout) would otherwise just sit
        // there until someone runs queue:work by hand. This piggybacks on the
        // existing schedule:run cron (already firing every minute) to work
        // through the queue instead. `meta` is drained before `default` so a
        // media/responsive-image backlog can never delay a Meta CAPI event.
        // --stop-when-empty exits as soon as both queues are clear rather
        // than idling; --max-time=50 is a safety net so a run can't still be
        // going when the next minute's cron tick starts.
        // WhatsApp lanes after meta and before default: P1 (codes, confirmations,
        // rider links) is always taken first; throttled messages wait as delayed
        // jobs, not in a sleeping worker.
        $schedule->command('queue:work --queue=meta,messaging-p1,messaging,messaging-p2,messaging-p3,default --stop-when-empty --max-time=50')
            ->everyMinute()
            ->withoutOverlapping();

        // Hourly rather than daily since the hold is measured in days; this keeps
        // a commission from sitting cleared-but-uncredited for up to a day longer
        // than its actual hold window.
        $schedule->job(new ClearAffiliateHoldsJob)->hourly();

        // Daily, not hourly — a 21-day inactivity window doesn't need
        // hourly granularity the way a multi-day hold does.
        $schedule->job(new DemoteInactiveAffiliatesJob)->daily();

        // Ticks hourly and lets each vendor's own reminder_frequency decide whether
        // it is actually due, so per-store cadence and quiet hours are data rather
        // than schedule definitions. withoutOverlapping guards the shared host:
        // a run that stalls on a slow WhatsApp API must not stack up behind itself.
        $schedule->command('storekeeper:remind')
            ->hourly()
            ->withoutOverlapping();

        // Also hourly, for the same reason: each vendor's daily_summary_time
        // decides whether its summary is due. An hourly tick that mostly does
        // nothing is the cost of letting every store pick its own hour without
        // a schedule entry per store.
        // Every fifteen minutes rather than hourly: the send time is a specific
        // clock time a vendor picked, and an hourly tick would round it up to the
        // next hour — 14:43 would not go out until 15:00. The run is a cheap
        // no-op for every vendor that is not due.
        $schedule->command('vendor:daily-summary')
            ->everyFifteenMinutes()
            ->withoutOverlapping();

        // Hourly for the same reason as the affiliate hold above: the 24h
        // staleness window doesn't need finer granularity, but a reservation
        // sitting stuck for up to a day longer than that window blocks real
        // stock from real buyers the whole time it waits.
        $schedule->job(new ReleaseStaleReservationsJob)->hourly();

        // Count schedules (Stock Take, Phase 5): each runs once per Lagos day,
        // so an hourly tick that mostly does nothing is safe, and a missed
        // tick catches up within the hour.
        $schedule->command('stock-take:run-schedules')
            ->hourly()
            ->withoutOverlapping();

        // Stock Take WhatsApp reminders (Phase 5b): at most one per branch
        // per type per Lagos day, so hourly is safe. After the schedules, so
        // a count made this hour is seen.
        $schedule->command('stock-take:send-reminders')
            ->hourlyAt(20)
            ->withoutOverlapping();

        // Packed but not handed over: a reminder to admin dispatch, not the
        // storekeeper. The command keeps its own interval between reminders.
        $schedule->command('dispatch:remind-packed')
            ->hourly()
            ->withoutOverlapping();

        // Daily, in the morning: the threshold is measured in days, and the
        // action it asks for — walk the cash to somebody — can only happen in
        // working hours anyway. The command keeps its own per-vendor clock so a
        // branch sitting on money for a fortnight gets a few reminders rather
        // than one every single day.
        // Timezone stated explicitly: app.timezone is UTC, so an unqualified
        // 09:00 here would reach a Lagos storekeeper at 10:00.
        $schedule->command('cash:alert-unremitted')
            ->dailyAt('09:00')
            ->timezone('Africa/Lagos')
            ->withoutOverlapping();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Both handlers below exist for the same reason: an error page the user
        // cannot act on is worse than useless. A 403 and a 419 are each a dead
        // end that tells someone what went wrong but not what to do about it,
        // and both land most often on people who simply need to sign in.

        // Sends someone to the sign-in form, remembering where they were headed
        // so they arrive there once they are in — a 403 on /plug becomes "log
        // in, then land on /plug" rather than a wall.
        $toLogin = function (Request $request, string $message): ?RedirectResponse {
            $login = rescue(fn () => route('login'), null, false);

            if (blank($login)) {
                return null;
            }

            // Only for page loads. Remembering a POST url would replay the
            // submission after login, which is not what anyone wants.
            if ($request->isMethod('GET') && rtrim($request->url(), '/') !== rtrim($login, '/')) {
                session()->put('url.intended', $request->fullUrl());
            }

            session()->flash('status', $message);

            return new RedirectResponse($login);
        };

        // 419: the session died between opening a form and submitting it. The
        // default "Page Expired" page is at its worst on the login form itself,
        // where it strands someone who was already trying to sign in.
        $exceptions->render(function (Throwable $e, Request $request) use ($toLogin): ?RedirectResponse {
            $isExpired = $e instanceof TokenMismatchException
                || ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 419);

            if (! $isExpired || $request->expectsJson()) {
                return null;
            }

            // A page left open, still signed in, but with an old token (they
            // signed in again in another tab). The login page would send its
            // background request straight on to the dashboard, which answers
            // 405; the panel then reports the error with another request that
            // fails the same way, every few seconds, all night. A plain 419
            // lets Livewire ask once whether to refresh the page. Each panel
            // must also leave 419 to Livewire (disabledErrorNotification).
            if ($request->hasHeader('X-Livewire') && auth()->check()) {
                return null;
            }

            return $toLogin($request, 'Your session timed out before that went through — please sign in again.');
        });

        // A rider's dispatch link that has expired, been altered, or been
        // replaced: riders have no account, so the login bounce below would be
        // a dead end. Tell them plainly instead, still as a 403.
        $exceptions->render(function (InvalidSignatureException $e, Request $request) {
            // A monthly statement link (expired or altered): the person it was
            // sent to may have no account either.
            if ($request->is('statement/*')) {
                return response()->view('statements.shared-closed', ['link' => null], 403);
            }

            if (! $request->is('dispatch/*')) {
                return null;
            }

            return response()->view('dispatch.expired', [], 403);
        });

        // 403: never a dead end. Where the user goes depends on what they can
        // actually reach from here.
        $exceptions->render(function (Throwable $e, Request $request) use ($toLogin): ?RedirectResponse {
            $isForbidden = $e instanceof AuthorizationException
                || ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 403);

            if (! $isForbidden) {
                return null;
            }

            // Only real page loads. Livewire and JSON callers can't follow a 302
            // and surface the failure themselves.
            if (! $request->isMethod('GET') || $request->expectsJson() || $request->hasHeader('X-Livewire')) {
                return null;
            }

            $panel = Filament::getCurrentPanel();
            $signedIn = $panel ? $panel->auth()->check() : auth()->check();

            // Nobody is signed in. This is the common case behind a bare 403 on
            // /plug: the vendor panel has no login route of its own, so Filament
            // has nowhere to bounce an anonymous visitor and throws instead.
            if (! $signedIn) {
                return $toLogin($request, 'Please sign in to continue.');
            }

            $home = $panel ? rescue(fn () => $panel->getUrl(Filament::getTenant()), null, false) : null;

            // Signed in, and the panel has somewhere better to put them — a
            // stale link or bookmark pointing at a page their role no longer
            // covers goes back to the panel dashboard.
            if (filled($home) && rtrim($request->url(), '/') !== rtrim($home, '/')) {
                Notification::make()
                    ->title('You do not have access to that page')
                    ->warning()
                    ->send();

                // Built directly rather than via redirect(), whose helper resolves to
                // Livewire's fluent redirector and doesn't return a RedirectResponse.
                return new RedirectResponse($home);
            }

            // Signed in, but this panel itself is what was refused — a customer
            // opening /plug, say. Redirecting into the panel would loop, so land
            // them on their account instead.
            $account = rescue(fn () => route('account.profile'), null, false);

            if (filled($account) && rtrim($request->url(), '/') !== rtrim($account, '/')) {
                session()->flash('status', 'That area is for store owners. Here is your account instead.');

                return new RedirectResponse($account);
            }

            return null;
        });
    })->create();
