<?php

namespace App\Filament\Vendor\Pages;

use App\Models\User;
use App\Models\Vendor;
use App\Support\Auth\AccountSessions;
use App\Support\Auth\SecurityLog;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;

/**
 * The signed-in person's own account, from the user menu (top right):
 * name and email, password, two-factor sign-in, and signing out of every
 * other browser and till.
 *
 * Until this, the owner of a paid shop had nowhere in the shop to change
 * their password. Free shops keep theirs on Shop Profile, so this page is
 * not offered there.
 *
 * Someone given a temporary password from Team Members is sent here and kept
 * here (RequirePasswordChange) until they choose their own.
 */
class MyAccount extends Page
{
    use InteractsWithForms;

    protected static ?string $slug = 'my-account';

    protected static ?string $title = 'My Account';

    protected string $view = 'filament.vendor.pages.my-account';

    public ?array $details = [];

    public ?array $passwordData = [];

    /** Shown once, straight after two-factor is turned on or codes are renewed. */
    public bool $showRecoveryCodes = false;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        $vendor = filament()->getTenant();

        return auth()->check() && $vendor instanceof Vendor && ! $vendor->isFreePlan();
    }

    public function mount(): void
    {
        $user = $this->user();

        $this->detailsForm->fill([
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
        ]);

        $this->passwordForm->fill();
    }

    public function detailsForm(Schema $schema): Schema
    {
        return $schema
            ->statePath('details')
            ->components([
                TextInput::make('name')
                    ->label('Your name')
                    ->required()
                    ->maxLength(255),

                TextInput::make('email')
                    ->label('Email')
                    ->helperText('You sign in with this, and password reset links are sent here.')
                    ->email()
                    ->required()
                    ->maxLength(255)
                    ->unique(table: 'users', column: 'email', ignorable: fn () => $this->user())
                    ->validationMessages(['unique' => 'That email already belongs to another account.']),

                TextInput::make('phone')
                    ->label('Phone (optional)')
                    ->tel()
                    ->maxLength(30),
            ]);
    }

    public function passwordForm(Schema $schema): Schema
    {
        return $schema
            ->statePath('passwordData')
            ->components([
                TextInput::make('current_password')
                    ->label(fn () => $this->user()->must_change_password ? 'Temporary password you were given' : 'Current password')
                    ->password()
                    ->revealable()
                    ->required()
                    ->currentPassword(),

                TextInput::make('new_password')
                    ->label('New password')
                    ->helperText('At least 8 characters, with a capital letter, a small letter, a number and a symbol.')
                    ->password()
                    ->revealable()
                    ->required()
                    ->rule(Password::default())
                    ->different('current_password'),

                TextInput::make('new_password_confirmation')
                    ->label('Type the new password again')
                    ->password()
                    ->revealable()
                    ->required()
                    ->same('new_password'),
            ]);
    }

    public function saveDetails(): void
    {
        $data = $this->detailsForm->getState();
        $user = $this->user();

        $oldEmail = $user->email;

        $user->forceFill([
            'name' => trim($data['name']),
            'email' => strtolower(trim($data['email'])),
            'phone' => filled($data['phone'] ?? null) ? trim($data['phone']) : null,
        ])->save();

        if ($user->email !== $oldEmail) {
            SecurityLog::record($user, 'email_changed', 'Changed their sign-in email', [
                'from' => $oldEmail,
                'to' => $user->email,
            ]);
        }

        Notification::make()->title('Your details are saved')->success()->send();
    }

    public function changePassword(): void
    {
        $data = $this->passwordForm->getState();
        $user = $this->user();

        $wasTemporary = (bool) $user->must_change_password;

        $user->forceFill([
            'password' => $data['new_password'],
            'must_change_password' => false,
        ])->save();

        // This browser stays signed in under the new password; Filament's
        // AuthenticateSession would otherwise see the old one and sign it out.
        if (request()->hasSession()) {
            request()->session()->put('password_hash_'.Filament::getAuthGuard(), $user->getAuthPassword());
        }

        AccountSessions::afterPasswordChange($user, request()->hasSession() ? request()->session()->getId() : null);

        SecurityLog::record($user, 'password_changed', $wasTemporary
            ? 'Replaced their temporary password with their own'
            : 'Changed their password');

        $this->passwordForm->fill();

        Notification::make()
            ->title('Password changed')
            ->body('Any other browser or till you were signed in to will ask you to sign in again.')
            ->success()
            ->send();

        if ($wasTemporary) {
            $this->redirect(Dashboard::getUrl(), navigate: false);
        }
    }

    // ── Two-factor sign-in ───────────────────────────────────────────────

    public function enableTwoFactorAction(): Action
    {
        return Action::make('enableTwoFactor')
            ->label('Turn on two-factor sign-in')
            ->icon(Heroicon::OutlinedShieldCheck)
            ->visible(fn (): bool => ! $this->user()->hasEnabledTwoFactorAuthentication())
            ->modalHeading('Turn on two-factor sign-in')
            ->modalDescription('Open an authenticator app on your phone (Google Authenticator, Microsoft Authenticator or similar), add an account, and scan this code. Then type the 6-digit number the app shows.')
            ->modalSubmitActionLabel('Turn on')
            ->mountUsing(function (): void {
                // Keeps a secret already made for an earlier, unfinished try,
                // so the code scanned then still works.
                app(EnableTwoFactorAuthentication::class)($this->user());
            })
            ->schema([
                View::make('filament.vendor.pages.partials.two-factor-qr')
                    ->viewData(fn (): array => $this->twoFactorSetupData()),

                TextInput::make('code')
                    ->label('6-digit code from the app')
                    ->required()
                    ->rule('digits:6')
                    ->inputMode('numeric')
                    ->autocomplete('one-time-code'),
            ])
            ->action(function (array $data, Action $action): void {
                try {
                    app(ConfirmTwoFactorAuthentication::class)($this->user(), $data['code']);
                } catch (ValidationException) {
                    Notification::make()
                        ->title('That code did not match')
                        ->body('Check the phone\'s time is set automatically, then type the newest code the app shows.')
                        ->danger()
                        ->send();

                    $action->halt();
                }

                $this->showRecoveryCodes = true;

                Notification::make()
                    ->title('Two-factor sign-in is on')
                    ->body('Save the recovery codes below somewhere safe.')
                    ->success()
                    ->send();
            });
    }

    public function disableTwoFactorAction(): Action
    {
        return Action::make('disableTwoFactor')
            ->label('Turn off')
            ->color('danger')
            ->outlined()
            ->visible(fn (): bool => $this->user()->hasEnabledTwoFactorAuthentication())
            ->modalHeading('Turn off two-factor sign-in?')
            ->modalDescription('You will sign in with your password alone.')
            ->modalSubmitActionLabel('Turn off')
            ->schema([$this->passwordCheck()])
            ->action(function (): void {
                app(DisableTwoFactorAuthentication::class)($this->user());
                $this->showRecoveryCodes = false;

                Notification::make()->title('Two-factor sign-in is off')->warning()->send();
            });
    }

    public function showRecoveryCodesAction(): Action
    {
        return Action::make('showRecoveryCodes')
            ->label('Show recovery codes')
            ->color('gray')
            ->visible(fn (): bool => $this->user()->hasEnabledTwoFactorAuthentication() && ! $this->showRecoveryCodes)
            ->modalHeading('Show recovery codes')
            ->modalDescription('Each code signs you in once if you lose your phone.')
            ->modalSubmitActionLabel('Show')
            ->schema([$this->passwordCheck()])
            ->action(fn () => $this->showRecoveryCodes = true);
    }

    public function newRecoveryCodesAction(): Action
    {
        return Action::make('newRecoveryCodes')
            ->label('Make new codes')
            ->color('gray')
            ->visible(fn (): bool => $this->user()->hasEnabledTwoFactorAuthentication())
            ->requiresConfirmation()
            ->modalHeading('Make new recovery codes?')
            ->modalDescription('The old codes will stop working.')
            ->action(function (): void {
                app(GenerateNewRecoveryCodes::class)($this->user());
                $this->showRecoveryCodes = true;
                SecurityLog::record($this->user(), 'recovery_codes', 'Made new two-factor recovery codes');

                Notification::make()->title('New recovery codes made')->success()->send();
            });
    }

    public function hideRecoveryCodes(): void
    {
        $this->showRecoveryCodes = false;
    }

    // ── Signed in elsewhere ──────────────────────────────────────────────

    public function signOutElsewhereAction(): Action
    {
        return Action::make('signOutElsewhere')
            ->label('Sign out everywhere else')
            ->icon(Heroicon::OutlinedArrowRightStartOnRectangle)
            ->color('gray')
            ->modalHeading('Sign out everywhere else?')
            ->modalDescription('Every other browser, phone and till you are signed in to will ask for your password or PIN again. This browser stays signed in. Sales waiting on a till are kept and sent once you sign in there again.')
            ->modalSubmitActionLabel('Sign out everywhere else')
            ->schema([$this->passwordCheck()])
            ->action(function (): void {
                $user = $this->user();
                $browsers = AccountSessions::endOtherBrowsers($user, request()->hasSession() ? request()->session()->getId() : null);
                $tills = AccountSessions::endTills($user);

                SecurityLog::record($user, 'signed_out_elsewhere', 'Signed out of every other browser and till');

                Notification::make()
                    ->title('Signed out everywhere else')
                    ->body("{$browsers} browser(s) and {$tills} till(s) will ask you to sign in again.")
                    ->success()
                    ->send();
            });
    }

    // ── View data ────────────────────────────────────────────────────────

    public function getViewData(): array
    {
        $user = $this->user();

        return [
            'user' => $user,
            'mustChange' => (bool) $user->must_change_password,
            'twoFactorOn' => $user->hasEnabledTwoFactorAuthentication(),
            'recoveryCodes' => $this->showRecoveryCodes && $user->hasEnabledTwoFactorAuthentication()
                ? $user->recoveryCodes()
                : [],
            'signedIn' => AccountSessions::counts($user, request()->hasSession() ? request()->session()->getId() : null),
        ];
    }

    private function twoFactorSetupData(): array
    {
        $user = $this->user()->fresh();

        return [
            'svg' => $user->two_factor_secret ? $user->twoFactorQrCodeSvg() : null,
            'key' => $user->two_factor_secret ? decrypt($user->two_factor_secret) : null,
        ];
    }

    private function passwordCheck(): TextInput
    {
        return TextInput::make('password')
            ->label('Your password')
            ->password()
            ->revealable()
            ->required()
            ->currentPassword();
    }

    private function user(): User
    {
        /** @var User */
        return Auth::user();
    }
}
