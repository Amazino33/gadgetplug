<?php

namespace App\Providers;

use App\Listeners\ClaimGuestFeedActivity;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductStoreStock;
use App\Models\Store;
use App\Models\Vendor;
use App\Observers\OrderObserver;
use App\Observers\ProductObserver;
use App\Observers\ProductStoreStockObserver;
use App\Observers\StoreObserver;
use App\Observers\VendorObserver;
use Carbon\CarbonImmutable;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Ask GadgetPlug's model call, behind one interface (Phase 1.4). Resolved
        // through AiClient so a test (or another provider) can swap it there.
        $this->app->bind(\App\Services\Assistant\ChatModel::class, fn ($app) => $app->make(\App\Services\Assistant\AiClient::class));
        // A fresh one per request (and per test): see RequestMemo.
        $this->app->scoped(\App\Support\RequestMemo::class);
        // How a finalised monthly statement is sent. WhatsApp today; email can
        // be another StatementSender later.
        $this->app->bind(\App\Services\Statements\Sending\StatementSender::class, \App\Services\Statements\Sending\WhatsAppStatementSender::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Remembered answers (RequestMemo) that a change makes wrong are forgotten.
        \App\Models\Vendor::saved(fn () => \App\Support\RequestMemo::get()->forget('owns:'));
        \App\Models\Vendor::deleted(fn () => \App\Support\RequestMemo::get()->forget('owns:'));
        \App\Models\Store::saved(fn () => \App\Support\RequestMemo::get()->forget('stores:'));
        \App\Models\Store::deleted(fn () => \App\Support\RequestMemo::get()->forget('stores:'));
        foreach (['saved', 'deleted'] as $event) {
            \App\Models\Vendor::$event(fn () => \App\Support\RequestMemo::get()->forget('branch:'));
            \App\Models\Store::$event(fn () => \App\Support\RequestMemo::get()->forget('branch:'));
        }
        // Any role or permission given or taken (Spatie's events, switched on
        // in config/permission.php): remembered permission answers are wrong now.
        \Illuminate\Support\Facades\Event::listen([
            \Spatie\Permission\Events\RoleAttachedEvent::class,
            \Spatie\Permission\Events\RoleDetachedEvent::class,
            \Spatie\Permission\Events\PermissionAttachedEvent::class,
            \Spatie\Permission\Events\PermissionDetachedEvent::class,
        ], fn () => \App\Models\User::forgetRoleAnswers());

        $this->configureDefaults();
        Order::observe(OrderObserver::class);
        Vendor::observe(VendorObserver::class);
        Product::observe(ProductObserver::class);
        ProductStoreStock::observe(ProductStoreStockObserver::class);
        Store::observe(StoreObserver::class);

        // Hands a guest's feed likes to the account they just signed into, and
        // replays a save the login gate interrupted.
        Event::listen(Login::class, ClaimGuestFeedActivity::class);

        // Register Global System Announcement Modal for all Filament panels
        FilamentView::registerRenderHook(
            PanelsRenderHook::BODY_END,
            fn (): string => Blade::render('<livewire:system-announcement-modal />')
        );

        // Every panel: a tap that loads something shows it is loading — the
        // part being refreshed fades under three bouncing dots, and so does
        // the page when moving to another (resources/js/panel-loading.js).
        \Filament\Support\Facades\FilamentView::registerRenderHook(
            \Filament\View\PanelsRenderHook::HEAD_END,
            fn (): string => \Illuminate\Support\Facades\Blade::render("@vite('resources/js/panel-loading.js')")
        );
        // Your existing HTTPS force code
        if (config('app.env') === 'production') {
            URL::forceScheme('https');
        }

        // 2. Add this Super Admin bypass
        Gate::before(function ($user, $ability) {
            // isSuperAdmin(), not hasRole(): inside a shop's panel hasRole() looks
            // for the role in that shop's team, where the super admin has none.
            return $user->isSuperAdmin() ? true : null;
        });

        Role::deleting(function (Role $role): void {
            DB::table('model_has_roles')->where('role_id', $role->id)->delete();
            DB::table('role_has_permissions')->where('role_id', $role->id)->delete();

            // SET FOREIGN_KEY_CHECKS is MySQL-only syntax and is a hard error on
            // SQLite, which the test suite runs on.
            if (DB::getDriverName() === 'mysql') {
                DB::statement('SET FOREIGN_KEY_CHECKS=0');
            }
        });

        Role::deleted(function (Role $role): void {
            if (DB::getDriverName() === 'mysql') {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): Password => Password::min(8)
            ->mixedCase()
            ->letters()
            ->numbers()
            ->symbols()
            ->when(app()->isProduction(), fn ($p) => $p->uncompromised()),
        );
    }
}
