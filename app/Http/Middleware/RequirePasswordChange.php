<?php

namespace App\Http\Middleware;

use App\Filament\Vendor\Pages\MyAccount;
use App\Models\User;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;

/**
 * Someone signed in with a temporary password (set by the owner from Team
 * Members) sees My Account and nothing else in the shop until they choose
 * their own. Otherwise the owner would know a working password to a staff
 * account for as long as the staff member never thought to change it.
 *
 * Tenant middleware, registered persistent, so Livewire requests from a page
 * that was already open are held back too.
 */
class RequirePasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        // auth(), not $request->user(): for a Livewire update Livewire replays
        // this against a stand-in request that may carry no user resolver.
        $user = auth()->user();

        if (! $user instanceof User || ! $user->must_change_password) {
            return $next($request);
        }

        if ($request->routeIs('filament.vendor.pages.my-account')) {
            return $next($request);
        }

        if (Livewire::isLivewireRequest() || ! $request->isMethod('GET')) {
            abort(403, 'Choose your own password in My Account first.');
        }

        Notification::make()
            ->title('Choose your own password first')
            ->body('You signed in with a temporary password.')
            ->warning()
            ->send();

        return redirect()->to(MyAccount::getUrl());
    }
}
