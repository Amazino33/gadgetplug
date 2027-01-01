<?php

namespace App\Filament\Vendor\Pages;

use App\Mail\VendorInviteMail;
use App\Models\User;
use App\Models\Vendor;
use App\Services\FreePlan\FreeShopApplications;
use App\Support\Auth\AccountSessions;
use App\Support\Auth\SecurityLog;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

class TeamMembers extends Page
{
    protected static ?int $navigationSort = 6;

    protected static string|null|\UnitEnum $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Team Members';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?string $title = 'Team Members';

    protected string $view = 'filament.vendor.pages.team-members';

    public static function canAccess(): bool
    {
        $vendor = filament()->getTenant();
        $user = auth()->user();

        return $vendor && (
            $user->isSuperAdmin() ||
            $vendor->isOwner($user) ||
            $user->hasVendorPermission($vendor->id, 'view_team_members')
        );
    }

    public function getViewData(): array
    {
        $vendor = filament()->getTenant();
        setPermissionsTeamId($vendor->id);

        return [
            'owner' => $vendor->user,
            'members' => $vendor->users()->whereDoesntHave('counterProfile')->get(), // counters: Inventory → Counters
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('invite')
                ->label('Invite Member')
                ->icon(Heroicon::OutlinedEnvelope)
                ->schema([
                    TextInput::make('email')
                        ->email()
                        ->required()
                        ->label('Email Address'),

                    Select::make('role_id')
                        ->label('Role')
                        ->options(fn () => $this->vendorRoleOptions())
                        ->searchable()
                        ->placeholder('Select a role…')
                        ->helperText('Create roles first via Settings → Roles.'),
                ])
                ->action(function (array $data): void {
                    $this->inviteMember($data['email'], $data['role_id'] ?? null);
                }),

            Action::make('setPosPin')
                ->label('Set Sales Point PIN')
                ->icon(Heroicon::OutlinedFingerPrint)
                ->schema([
                    Select::make('user_id')
                        ->label('Staff Member')
                        ->options(fn () => filament()->getTenant()->users()->get()->pluck('name', 'id'))
                        ->searchable()
                        ->required(),

                    // Exactly 4: the till's keypad and its sign-in both take
                    // four digits, so a 5- or 6-digit PIN could never be used.
                    TextInput::make('pin')
                        ->label('New PIN (4 digits)')
                        ->password()
                        ->rule('digits:4')
                        ->inputMode('numeric')
                        ->required(),
                ])
                ->action(function (array $data, Action $action): void {
                    $vendor = filament()->getTenant();
                    $user = $vendor->users()->whereKey($data['user_id'])->first();

                    if (! $user) {
                        return;
                    }

                    // The till signs in whoever's PIN matches first, so two
                    // people sharing one would ring sales under each other's name.
                    if (self::pinTakenInVendor($vendor, $data['pin'], $user->id)) {
                        Notification::make()
                            ->title('That PIN is already used in this business')
                            ->body('Choose a different 4-digit PIN.')
                            ->danger()
                            ->send();

                        $action->halt();
                    }

                    $user->update(['pos_pin' => Hash::make($data['pin'])]);
                    Notification::make()->title('Sales Point PIN set for '.$user->name)->success()->send();
                }),

            Action::make('assignRole')
                ->label('Assign Role')
                ->icon(Heroicon::OutlinedShieldCheck)
                ->schema([
                    Select::make('user_id')
                        ->label('Member')
                        ->options(fn () => filament()->getTenant()->users()->get()->pluck('name', 'id'))
                        ->searchable()
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (callable $set, $state) {
                            if (! $state) {
                                return;
                            }
                            $vendor = filament()->getTenant();
                            setPermissionsTeamId($vendor->id);
                            $user = User::find($state);
                            if (! $user) {
                                return;
                            }
                            $set('role_id', $user->roles->first()?->id);
                        }),

                    Select::make('role_id')
                        ->label('Role')
                        ->options(fn () => $this->vendorRoleOptions())
                        ->searchable()
                        ->placeholder('Select a role…')
                        ->helperText('Create and configure roles via Settings → Roles.'),
                ])
                ->action(function (array $data): void {
                    $this->assignMemberRole($data['user_id'], $data['role_id'] ?? null);
                }),
        ];
    }

    private function vendorRoleOptions(): array
    {
        $vendorId = filament()->getTenant()->id;

        return Role::where('team_id', $vendorId)
            ->pluck('name', 'id')
            ->map(fn ($name) => Str::headline($name))
            ->toArray();
    }

    protected function inviteMember(string $email, ?int $roleId): void
    {
        $vendor = filament()->getTenant();
        $user = User::where('email', $email)->first();

        if ($user) {
            if (! $vendor->users()->where('user_id', $user->id)->exists()) {
                $vendor->users()->attach($user->id);
            }

            if ($roleId) {
                setPermissionsTeamId($vendor->id);
                $user->syncRoles([$roleId]);
                $user->syncPermissions([]);
            }

            activity()->causedBy(auth()->user())
                ->withProperties(['email' => $email])
                ->tap(fn ($a) => $a->vendor_id = $vendor->id)
                ->log("Added {$user->name} to the team");

            Notification::make()->title('Member added successfully')->success()->send();
        } else {
            $token = Str::random(32);

            cache()->put("vendor_invite_{$token}", [
                'vendor_id' => $vendor->id,
                'email' => $email,
                'role_id' => $roleId,
            ], now()->addDays(7));

            Mail::to($email)->send(new VendorInviteMail($vendor, $token, $email));

            activity()->causedBy(auth()->user())
                ->withProperties(['email' => $email])
                ->tap(fn ($a) => $a->vendor_id = $vendor->id)
                ->log("Invited {$email} to the team");

            Notification::make()->title('Invite sent to '.$email)->success()->send();
        }
    }

    protected function assignMemberRole(int $userId, ?int $roleId): void
    {
        $vendor = filament()->getTenant();
        $member = User::find($userId);
        if (! $member) {
            return;
        }

        setPermissionsTeamId($vendor->id);
        $member->unsetRelation('roles');

        if ($roleId) {
            $member->syncRoles([$roleId]);
            $member->syncPermissions([]);
        } else {
            $member->syncRoles([]);
            $member->syncPermissions([]);
        }

        $roleName = $roleId ? Role::find($roleId)?->name : 'none';
        activity()->causedBy(auth()->user())
            ->performedOn($member)
            ->withProperties(['role' => $roleName])
            ->tap(fn ($a) => $a->vendor_id = $vendor->id)
            ->log("Assigned role \"{$roleName}\" to {$member->name}");

        Notification::make()->title('Role assigned to '.$member->name)->success()->send();
        $this->dispatch('$refresh');
    }

    public function removeMember(int $userId): void
    {
        $vendor = filament()->getTenant();
        $user = auth()->user();

        if (! $vendor->isOwner($user) && ! $user->isSuperAdmin()) {
            Notification::make()->title('Unauthorized')->danger()->send();

            return;
        }

        $member = User::find($userId);
        if ($member) {
            setPermissionsTeamId($vendor->id);
            $member->syncRoles([]);
            $member->syncPermissions([]);
            $vendor->users()->detach($userId);

            // Their tills in this shop's branches sign out now, not at the
            // till's next request.
            AccountSessions::endTillsFor($member, $vendor);

            activity()->causedBy($user)
                ->withProperties(['removed_user' => $member->name])
                ->tap(fn ($a) => $a->vendor_id = $vendor->id)
                ->log("Removed {$member->name} from the team");

            Notification::make()->title('Member removed')->success()->send();
        }

        $this->dispatch('$refresh');
    }

    // ── Per-person account help: password and signing out ───────────────

    /** Owner and super admin only, as with removing someone. */
    public function canManageAccounts(): bool
    {
        $vendor = filament()->getTenant();
        $user = auth()->user();

        return $vendor && ($vendor->isOwner($user) || $user->isSuperAdmin());
    }

    public function passwordAction(): Action
    {
        return Action::make('password')
            ->label('Password')
            ->icon(Heroicon::OutlinedKey)
            ->link()
            ->size('sm')
            ->visible(fn (): bool => $this->canManageAccounts())
            ->modalHeading(fn (array $arguments): string => 'Password for '.($this->teamMember($arguments)?->name ?? 'this person'))
            ->modalSubmitActionLabel('Continue')
            ->schema(function (array $arguments): array {
                $member = $this->teamMember($arguments);
                $linkBlocked = $member ? self::resetLinkBlockedReason($member) : null;
                $tempBlocked = $member ? self::temporaryPasswordBlockedReason($member, filament()->getTenant()) : null;

                return [
                    Radio::make('how')
                        ->label('How should they get a new password?')
                        ->options([
                            'link' => 'Email them a reset link',
                            'temporary' => 'Give them a temporary password',
                        ])
                        ->descriptions([
                            'link' => $linkBlocked ?? 'They choose their own password from the link sent to '.$member?->email.'. You never see it.',
                            'temporary' => $tempBlocked ?? 'For someone without working email. You tell them the password; the first time they sign in, they must choose their own.',
                        ])
                        ->disableOptionWhen(fn (string $value): bool => ($value === 'link' && $linkBlocked) || ($value === 'temporary' && $tempBlocked))
                        ->default($linkBlocked ? ($tempBlocked ? null : 'temporary') : 'link')
                        ->required()
                        ->live(),

                    TextInput::make('temporary')
                        ->label('Temporary password')
                        ->helperText('Made up for you. You can change it. Tell it to them in person, not in a group chat.')
                        ->default(fn (): string => self::makeTemporaryPassword())
                        ->visible(fn (Get $get): bool => $get('how') === 'temporary')
                        ->required(fn (Get $get): bool => $get('how') === 'temporary')
                        ->rule(Password::default()),
                ];
            })
            ->action(function (array $data, array $arguments, Action $action): void {
                $vendor = filament()->getTenant();
                $member = $this->teamMember($arguments);

                if (! $member || ! $this->canManageAccounts()) {
                    Notification::make()->title('Unauthorized')->danger()->send();
                    $action->halt();
                }

                if ($data['how'] === 'temporary') {
                    $this->giveTemporaryPassword($member, $vendor, $data['temporary'], $action);
                } else {
                    $this->sendResetLink($member, $vendor, $action);
                }
            });
    }

    public function signOutAction(): Action
    {
        return Action::make('signOut')
            ->label('Sign out')
            ->icon(Heroicon::OutlinedArrowRightStartOnRectangle)
            ->link()
            ->size('sm')
            ->color('gray')
            ->visible(fn (): bool => $this->canManageAccounts())
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Sign '.($this->teamMember($arguments)?->name ?? 'this person').' out everywhere?')
            ->modalDescription('Every browser and till they are signed in to will ask for their password or PIN again. Sales waiting on a till are kept and sent once they sign in again.')
            ->modalSubmitActionLabel('Sign out')
            ->action(function (array $arguments, Action $action): void {
                $vendor = filament()->getTenant();
                $member = $this->teamMember($arguments);

                if (! $member || ! $this->canManageAccounts()) {
                    Notification::make()->title('Unauthorized')->danger()->send();
                    $action->halt();
                }

                // Someone who also works for another business keeps their
                // sign-in there: this shop can only end its own tills.
                if (self::worksOnlyHere($member, $vendor)) {
                    AccountSessions::endOtherBrowsers($member);
                    AccountSessions::endTills($member);
                    $body = 'They are signed out of every browser and till.';
                } else {
                    AccountSessions::endTillsFor($member, $vendor);
                    $body = 'They also work for another business, so only this business\'s tills were signed out. Remove them from the team to stop their access here.';
                }

                SecurityLog::record($member, 'signed_out_by_owner', auth()->user()->name." signed {$member->name} out everywhere", by: auth()->user(), onlyVendor: $vendor);

                Notification::make()->title("{$member->name} is signed out")->body($body)->success()->send();
            });
    }

    private function sendResetLink(User $member, Vendor $vendor, Action $action): void
    {
        if ($reason = self::resetLinkBlockedReason($member)) {
            Notification::make()->title('No reset link sent')->body($reason)->danger()->send();
            $action->halt();
        }

        $status = PasswordBroker::broker(config('fortify.passwords'))->sendResetLink(['email' => $member->email]);

        if ($status !== PasswordBroker::RESET_LINK_SENT) {
            Notification::make()
                ->title('No reset link sent')
                ->body($status === PasswordBroker::RESET_THROTTLED
                    ? 'A link was sent to them moments ago. Ask them to check their email, including spam, or try again in a minute.'
                    : __($status))
                ->danger()
                ->send();
            $action->halt();
        }

        SecurityLog::record($member, 'reset_link_sent', auth()->user()->name." sent {$member->name} a password reset link", by: auth()->user(), onlyVendor: $vendor);

        Notification::make()
            ->title('Reset link sent to '.$member->email)
            ->body('Ask them to check their email, including spam. The link works for 60 minutes.')
            ->success()
            ->send();
    }

    private function giveTemporaryPassword(User $member, Vendor $vendor, string $password, Action $action): void
    {
        if ($reason = self::temporaryPasswordBlockedReason($member, $vendor)) {
            Notification::make()->title('Password not changed')->body($reason)->danger()->send();
            $action->halt();
        }

        $member->forceFill([
            'password' => $password,
            'must_change_password' => true,
        ])->save();

        // Whoever was signed in as them, wherever, is out.
        AccountSessions::afterPasswordChange($member);

        SecurityLog::record($member, 'temporary_password', auth()->user()->name." gave {$member->name} a temporary password", by: auth()->user(), onlyVendor: $vendor);

        Notification::make()
            ->title("Temporary password set for {$member->name}")
            ->body("Tell them: {$password} . They sign in with {$member->email} and will be asked to choose their own password straight away.")
            ->success()
            ->persistent()
            ->send();
    }

    /** A member of this business, never its owner. Arguments come from the browser. */
    private function teamMember(array $arguments): ?User
    {
        $vendor = filament()->getTenant();
        $id = (int) ($arguments['user'] ?? 0);

        if (! $vendor || $id <= 0 || $id === (int) $vendor->user_id) {
            return null;
        }

        return $vendor->users()->whereKey($id)->first();
    }

    public static function resetLinkBlockedReason(User $member): ?string
    {
        if (FreeShopApplications::isPlaceholderEmail($member->email)) {
            return 'They have no real email address, so a link cannot reach them.';
        }

        return null;
    }

    /**
     * An owner may set a password only for someone whose account is theirs to
     * look after: a person who works for this business alone. Otherwise one
     * shop owner could take over an account another business (or the
     * platform) relies on.
     */
    public static function temporaryPasswordBlockedReason(User $member, Vendor $vendor): ?string
    {
        if ($member->isSuperAdmin() || self::hasPlatformRole($member)) {
            return 'This account has platform access. Only they, or the platform, can change its password.';
        }

        if ($member->ownsAnyBusiness()) {
            return 'They own a business on this platform. Send them a reset link instead.';
        }

        if (! self::worksOnlyHere($member, $vendor)) {
            return 'They also work for another business. Send them a reset link instead.';
        }

        return null;
    }

    private static function worksOnlyHere(User $member, Vendor $vendor): bool
    {
        return $member->businessIds() === [(int) $vendor->id];
    }

    private static function hasPlatformRole(User $member): bool
    {
        return DB::table('model_has_roles')
            ->where('model_id', $member->getKey())
            ->where('model_type', $member->getMorphClass())
            ->whereNull('team_id')
            ->exists();
    }

    private static function pinTakenInVendor(Vendor $vendor, string $pin, int $exceptUserId): bool
    {
        $people = $vendor->users()->whereNotNull('pos_pin')->where('users.id', '!=', $exceptUserId)->get();

        if ($vendor->user && $vendor->user->id !== $exceptUserId && $vendor->user->pos_pin) {
            $people->push($vendor->user);
        }

        return $people->contains(fn (User $person) => Hash::check($pin, $person->pos_pin));
    }

    /** Easy to read out and type on a phone, and passes the password rules: "Kemota-4821". */
    public static function makeTemporaryPassword(): string
    {
        $consonants = str_split('bdfghjkmnprstvz');
        $vowels = str_split('aeiou');

        $word = '';
        for ($i = 0; $i < 3; $i++) {
            $word .= $consonants[random_int(0, count($consonants) - 1)].$vowels[random_int(0, count($vowels) - 1)];
        }

        return ucfirst($word).'-'.str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }
}
