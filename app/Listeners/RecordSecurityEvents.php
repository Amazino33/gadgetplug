<?php

namespace App\Listeners;

use App\Models\User;
use App\Models\Vendor;
use App\Support\Auth\AccountSessions;
use App\Support\Auth\SecurityLog;
use App\Support\WhatsAppNumber;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Str;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Fortify;

/**
 * Sign-in history for the shop's Activity Log (see SecurityLog). Each handler
 * is wrapped so a logging fault can never stop someone signing in.
 */
class RecordSecurityEvents
{
    public function subscribe(Dispatcher $events): array
    {
        return [
            Login::class => 'onLogin',
            Failed::class => 'onFailed',
            Lockout::class => 'onLockout',
            PasswordReset::class => 'onPasswordReset',
            TwoFactorAuthenticationConfirmed::class => 'onTwoFactorOn',
            TwoFactorAuthenticationDisabled::class => 'onTwoFactorOff',
            TwoFactorAuthenticationFailed::class => 'onTwoFactorFailed',
        ];
    }

    public function onLogin(Login $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        rescue(fn () => SecurityLog::record(
            $event->user,
            'login',
            $event->remember ? 'Signed in (remembered on this device)' : 'Signed in',
        ), report: false);
    }

    public function onFailed(Failed $event): void
    {
        rescue(function () use ($event) {
            $user = $event->user instanceof User
                ? $event->user
                : self::userFromLogin($event->credentials[Fortify::username()] ?? null);

            if ($user) {
                SecurityLog::record($user, 'login_failed', 'Wrong password entered, sign-in refused', by: $user);
            }
        }, report: false);
    }

    public function onLockout(Lockout $event): void
    {
        rescue(function () use ($event) {
            $user = self::userFromLogin($event->request->input(Fortify::username()));

            if ($user) {
                SecurityLog::record($user, 'login_locked', 'Too many wrong passwords, sign-in paused for a minute', by: $user);
            }
        }, report: false);
    }

    /**
     * The reset-link route. The person chose this password themselves, so a
     * temporary one no longer stands; and as with any password change, every
     * browser and till signs in again with it.
     */
    public function onPasswordReset(PasswordReset $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        rescue(function () use ($event) {
            $event->user->forceFill(['must_change_password' => false])->saveQuietly();
            AccountSessions::afterPasswordChange($event->user);
            SecurityLog::record($event->user, 'password_reset', 'Reset their password with an email link');
        }, report: false);
    }

    public function onTwoFactorOn(TwoFactorAuthenticationConfirmed $event): void
    {
        rescue(fn () => SecurityLog::record($event->user, 'two_factor_on', 'Turned on two-factor sign-in'), report: false);
    }

    public function onTwoFactorOff(TwoFactorAuthenticationDisabled $event): void
    {
        rescue(fn () => SecurityLog::record($event->user, 'two_factor_off', 'Turned off two-factor sign-in'), report: false);
    }

    public function onTwoFactorFailed(TwoFactorAuthenticationFailed $event): void
    {
        rescue(fn () => SecurityLog::record($event->user, 'two_factor_failed', 'Wrong two-factor code entered, sign-in refused'), report: false);
    }

    /**
     * Who a sign-in attempt was for, found the same way FortifyServiceProvider
     * signs people in: an email, or a free shop's WhatsApp number.
     */
    private static function userFromLogin(?string $login): ?User
    {
        $login = trim((string) $login);

        if ($login === '') {
            return null;
        }

        if (str_contains($login, '@')) {
            return User::where('email', Str::lower($login))->first();
        }

        $number = WhatsAppNumber::normalise($login);

        return $number
            ? Vendor::where('plan', Vendor::PLAN_FREE)->where('whatsapp', $number)->first()?->user
            : null;
    }
}
