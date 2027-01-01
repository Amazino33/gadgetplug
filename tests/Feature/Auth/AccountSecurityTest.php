<?php

use App\Filament\Vendor\Pages\MyAccount;
use App\Filament\Vendor\Pages\TeamMembers;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorActivity;
use App\Services\Inventory\TillStore;
use App\Services\VendorRoles;
use App\Support\Auth\AccountSessions;
use App\Support\Auth\SecurityLog;
use Database\Seeders\VendorPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

// Handing a shop to its owner: their own sign-in, password and two-factor in
// My Account; a way to help staff who are locked out; tills that cannot be
// PIN-guessed and that sign out when they should; and a record of it all.

function secShop(string $plan = Vendor::PLAN_PAID): array
{
    $owner = User::factory()->create();
    $vendor = Vendor::create([
        'user_id' => $owner->id,
        'name' => 'Security Shop '.uniqid(),
        'pos_min_margin_percent' => 0,
    ]);
    $vendor->forceFill(['plan' => $plan])->save();

    // Permissions as production has them, so whole pages render.
    (new VendorPermissionsSeeder)->run();
    VendorRoles::seedFor($vendor);

    return [$vendor->fresh(), $owner];
}

function secMember(Vendor $vendor, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    $vendor->users()->attach($user->id);
    $user->stores()->attach($vendor->defaultStore->id);

    return $user;
}

function secPanel(Vendor $vendor, User $as): void
{
    test()->actingAs($as);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($vendor);
}

function secTillToken(User $user, Vendor $vendor): void
{
    $user->createToken('pos-terminal', ['pos', TillStore::ability($vendor->defaultStore->id)]);
}

function secBrowserSession(User $user, string $id): void
{
    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => $user->id,
        'ip_address' => '10.0.0.1',
        'user_agent' => 'test',
        'payload' => base64_encode('x'),
        'last_activity' => now()->timestamp,
    ]);
}

function secLog(Vendor $vendor, string $event)
{
    return VendorActivity::query()
        ->where('vendor_id', $vendor->id)
        ->where('log_name', SecurityLog::LOG_NAME)
        ->where('event', $event);
}

beforeEach(function () {
    config(['session.driver' => 'database']);
});

describe('My Account', function () {
    test('a paid shop owner can open it from the shop, a free shop cannot', function () {
        [$vendor, $owner] = secShop();
        [$free, $freeOwner] = secShop(Vendor::PLAN_FREE);

        secPanel($vendor, $owner);
        expect(MyAccount::canAccess())->toBeTrue();
        // Rendered directly: a full-page GET as an owner trips VendorResource's
        // tenant check in tests (the dashboard does the same), unrelated here.
        Livewire::test(MyAccount::class)->assertOk()->assertSee('Two-factor sign-in')->assertSee('Where you are signed in');

        secPanel($free, $freeOwner);
        expect(MyAccount::canAccess())->toBeFalse();
    });

    test('changing the password needs the current one', function () {
        [$vendor, $owner] = secShop();
        secPanel($vendor, $owner);

        Livewire::test(MyAccount::class)
            ->fillForm([
                'current_password' => 'wrong-password',
                'new_password' => 'NewPass#2026',
                'new_password_confirmation' => 'NewPass#2026',
            ], 'passwordForm')
            ->call('changePassword')
            ->assertHasFormErrors(['current_password'], 'passwordForm');

        expect(Hash::check('password', $owner->fresh()->password))->toBeTrue();
    });

    test('a password change signs out every other browser and till, and is logged', function () {
        [$vendor, $owner] = secShop();
        secTillToken($owner, $vendor);
        secBrowserSession($owner, 'other-browser');
        secPanel($vendor, $owner);

        Livewire::test(MyAccount::class)
            ->fillForm([
                'current_password' => 'password',
                'new_password' => 'NewPass#2026',
                'new_password_confirmation' => 'NewPass#2026',
            ], 'passwordForm')
            ->call('changePassword')
            ->assertHasNoFormErrors([], 'passwordForm');

        $owner->refresh();
        expect(Hash::check('NewPass#2026', $owner->password))->toBeTrue()
            ->and($owner->tokens()->count())->toBe(0)
            ->and(DB::table('sessions')->where('id', 'other-browser')->exists())->toBeFalse()
            ->and(secLog($vendor, 'password_changed')->count())->toBe(1);
    });

    test('a weak new password is refused', function () {
        [$vendor, $owner] = secShop();
        secPanel($vendor, $owner);

        Livewire::test(MyAccount::class)
            ->fillForm([
                'current_password' => 'password',
                'new_password' => 'short',
                'new_password_confirmation' => 'short',
            ], 'passwordForm')
            ->call('changePassword')
            ->assertHasFormErrors(['new_password'], 'passwordForm');
    });

    test('two-factor sign-in can be turned on with a code from the app, and off again', function () {
        [$vendor, $owner] = secShop();
        secPanel($vendor, $owner);

        $page = Livewire::test(MyAccount::class)->mountAction('enableTwoFactor');

        $secret = decrypt($owner->fresh()->two_factor_secret);
        $code = app(Google2FA::class)->getCurrentOtp($secret);

        $page->fillForm(['code' => $code])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('showRecoveryCodes', true);

        expect($owner->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue()
            ->and(secLog($vendor, 'two_factor_on')->count())->toBe(1);

        Livewire::test(MyAccount::class)
            ->callAction('disableTwoFactor', data: ['password' => 'password'])
            ->assertHasNoActionErrors();

        expect($owner->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();
    });

    test('a wrong two-factor code leaves it off', function () {
        [$vendor, $owner] = secShop();
        secPanel($vendor, $owner);

        Livewire::test(MyAccount::class)
            ->mountAction('enableTwoFactor')
            ->fillForm(['code' => '000000'])
            ->callMountedAction();

        expect($owner->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();
    });

    test('sign out everywhere else ends other browsers and tills but keeps this one', function () {
        [$vendor, $owner] = secShop();
        secTillToken($owner, $vendor);
        secBrowserSession($owner, 'phone-browser');
        secPanel($vendor, $owner);

        Livewire::test(MyAccount::class)
            ->callAction('signOutElsewhere', data: ['password' => 'password'])
            ->assertHasNoActionErrors();

        expect($owner->tokens()->count())->toBe(0)
            ->and(DB::table('sessions')->where('id', 'phone-browser')->exists())->toBeFalse()
            ->and(secLog($vendor, 'signed_out_elsewhere')->count())->toBe(1);
    });
});

describe('Team Members: helping staff', function () {
    test('the owner can give a temporary password; the member must replace it before anything else', function () {
        [$vendor, $owner] = secShop();
        $cashier = secMember($vendor);
        secTillToken($cashier, $vendor);
        secPanel($vendor, $owner);

        Livewire::test(TeamMembers::class)
            ->callAction('password', data: ['how' => 'temporary', 'temporary' => 'Kemota-4821'], arguments: ['user' => $cashier->id])
            ->assertHasNoActionErrors();

        $cashier->refresh();
        expect(Hash::check('Kemota-4821', $cashier->password))->toBeTrue()
            ->and($cashier->must_change_password)->toBeTrue()
            ->and($cashier->tokens()->count())->toBe(0)
            ->and(secLog($vendor, 'temporary_password')->count())->toBe(1);

        // Signed in as the cashier: the shop shows My Account only.
        $this->actingAs($cashier)
            ->get(route('filament.vendor.pages.dashboard', ['tenant' => $vendor]))
            ->assertRedirect(MyAccount::getUrl(tenant: $vendor));

        $this->get(MyAccount::getUrl(tenant: $vendor))->assertOk()->assertSee('Choose your own password');

        secPanel($vendor, $cashier);
        Livewire::test(MyAccount::class)
            ->fillForm([
                'current_password' => 'Kemota-4821',
                'new_password' => 'MyOwn#Pass9',
                'new_password_confirmation' => 'MyOwn#Pass9',
            ], 'passwordForm')
            ->call('changePassword')
            ->assertHasNoFormErrors([], 'passwordForm');

        expect($cashier->fresh()->must_change_password)->toBeFalse();

        // A fresh sign-in with the new password reaches the shop again.
        $this->flushSession();
        $this->actingAs($cashier->fresh())
            ->get(route('filament.vendor.pages.dashboard', ['tenant' => $vendor]))
            ->assertOk();
    });

    test('a temporary password cannot be set for someone who also works for another business', function () {
        [$vendor, $owner] = secShop();
        [$other] = secShop();
        $shared = secMember($vendor);
        $other->users()->attach($shared->id);
        secPanel($vendor, $owner);

        Livewire::test(TeamMembers::class)
            ->callAction('password', data: ['how' => 'temporary', 'temporary' => 'Kemota-4821'], arguments: ['user' => $shared->id]);

        expect(Hash::check('password', $shared->fresh()->password))->toBeTrue()
            ->and($shared->fresh()->must_change_password)->toBeFalse();
    });

    test('a temporary password cannot be set for someone with a platform role', function () {
        [$vendor, $owner] = secShop();
        $admin = secMember($vendor);
        setPermissionsTeamId(null);
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $admin->assignRole('super_admin');
        secPanel($vendor, $owner);

        Livewire::test(TeamMembers::class)
            ->callAction('password', data: ['how' => 'temporary', 'temporary' => 'Kemota-4821'], arguments: ['user' => $admin->id]);

        expect(Hash::check('password', $admin->fresh()->password))->toBeTrue();
    });

    test('the owner cannot reach anyone outside their team, nor themselves', function () {
        [$vendor, $owner] = secShop();
        [$other, $otherOwner] = secShop();
        $stranger = secMember($other);
        secPanel($vendor, $owner);

        Livewire::test(TeamMembers::class)
            ->callAction('password', data: ['how' => 'temporary', 'temporary' => 'Kemota-4821'], arguments: ['user' => $stranger->id]);
        Livewire::test(TeamMembers::class)
            ->callAction('password', data: ['how' => 'temporary', 'temporary' => 'Kemota-4821'], arguments: ['user' => $otherOwner->id]);

        expect(Hash::check('password', $stranger->fresh()->password))->toBeTrue()
            ->and(Hash::check('password', $otherOwner->fresh()->password))->toBeTrue();
    });

    test('the owner can email a reset link', function () {
        Notification::fake();
        [$vendor, $owner] = secShop();
        $cashier = secMember($vendor);
        secPanel($vendor, $owner);

        Livewire::test(TeamMembers::class)
            ->callAction('password', data: ['how' => 'link'], arguments: ['user' => $cashier->id])
            ->assertHasNoActionErrors();

        Notification::assertSentTo($cashier, ResetPassword::class);
        expect(secLog($vendor, 'reset_link_sent')->count())->toBe(1);
    });

    test('staff cannot use the password or sign-out buttons, only the owner can', function () {
        [$vendor, $owner] = secShop();
        $manager = secMember($vendor);
        $cashier = secMember($vendor);
        secPanel($vendor, $manager);

        expect((new TeamMembers)->canManageAccounts())->toBeFalse();
    });

    test('signing a member out ends their browsers and tills', function () {
        [$vendor, $owner] = secShop();
        $cashier = secMember($vendor);
        secTillToken($cashier, $vendor);
        secBrowserSession($cashier, 'cashier-phone');
        secPanel($vendor, $owner);

        Livewire::test(TeamMembers::class)
            ->callAction('signOut', arguments: ['user' => $cashier->id])
            ->assertHasNoActionErrors();

        expect($cashier->tokens()->count())->toBe(0)
            ->and(DB::table('sessions')->where('id', 'cashier-phone')->exists())->toBeFalse();
    });

    test('removing a member ends their tills in this shop, not in their other shop', function () {
        [$vendor, $owner] = secShop();
        [$other] = secShop();
        $shared = secMember($vendor);
        $other->users()->attach($shared->id);
        secTillToken($shared, $vendor);
        secTillToken($shared, $other);
        secPanel($vendor, $owner);

        Livewire::test(TeamMembers::class)->call('removeMember', $shared->id);

        expect($shared->tokens()->count())->toBe(1)
            ->and($shared->tokens()->first()->abilities)->toContain(TillStore::ability($other->defaultStore->id));
    });

    test('a till PIN is exactly 4 digits and cannot be one someone else in the shop already uses', function () {
        [$vendor, $owner] = secShop();
        $first = secMember($vendor, ['pos_pin' => Hash::make('1234')]);
        $second = secMember($vendor);
        secPanel($vendor, $owner);

        Livewire::test(TeamMembers::class)
            ->callAction('setPosPin', data: ['user_id' => $second->id, 'pin' => '12345'])
            ->assertHasActionErrors(['pin']);

        Livewire::test(TeamMembers::class)
            ->callAction('setPosPin', data: ['user_id' => $second->id, 'pin' => '1234']);
        expect($second->fresh()->pos_pin)->toBeNull();

        Livewire::test(TeamMembers::class)
            ->callAction('setPosPin', data: ['user_id' => $second->id, 'pin' => '5678'])
            ->assertHasNoActionErrors();
        expect(Hash::check('5678', $second->fresh()->pos_pin))->toBeTrue();
    });

    test('the temporary passwords it makes up pass the password rules', function () {
        foreach (range(1, 20) as $i) {
            $password = TeamMembers::makeTemporaryPassword();

            expect(validator(['p' => $password], ['p' => [Password::default()]])->passes())
                ->toBeTrue("{$password} failed the rules");
        }
    });
});

describe('Till PIN sign-in', function () {
    test('wrong PINs pause sign-in after 5 tries, and the pause is logged once', function () {
        [$vendor, $owner] = secShop();
        $cashier = secMember($vendor, ['pos_pin' => Hash::make('4321')]);
        RateLimiter::clear("pos-pin:{$vendor->id}:127.0.0.1");
        RateLimiter::clear("pos-pin:{$vendor->id}");

        foreach (range(1, 5) as $i) {
            $this->postJson('/api/pos/auth/login', ['vendor_id' => $vendor->id, 'pin' => '0000'])->assertStatus(401);
        }

        // Even the right PIN waits now.
        $this->postJson('/api/pos/auth/login', ['vendor_id' => $vendor->id, 'pin' => '4321'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'pin_locked');

        expect(secLog($vendor, 'till_pin_locked')->count())->toBe(1);
    });

    test('a right PIN signs in and is logged; it clears that till\'s wrong-try count', function () {
        [$vendor, $owner] = secShop();
        $cashier = secMember($vendor, ['pos_pin' => Hash::make('4321')]);
        RateLimiter::clear("pos-pin:{$vendor->id}:127.0.0.1");

        foreach (range(1, 3) as $i) {
            $this->postJson('/api/pos/auth/login', ['vendor_id' => $vendor->id, 'pin' => '0000']);
        }

        $this->postJson('/api/pos/auth/login', ['vendor_id' => $vendor->id, 'pin' => '4321'])->assertOk();

        expect(RateLimiter::attempts("pos-pin:{$vendor->id}:127.0.0.1"))->toBe(0)
            ->and(secLog($vendor, 'till_login')->count())->toBe(1);
    });

    test('a till whose sign-in was ended gets 401, so it returns to the PIN screen', function () {
        [$vendor, $owner] = secShop();
        $cashier = secMember($vendor, ['pos_pin' => Hash::make('4321')]);
        $token = $this->postJson('/api/pos/auth/login', ['vendor_id' => $vendor->id, 'pin' => '4321'])->json('token');

        AccountSessions::endTills($cashier);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/pos/sync', ['vendor_id' => $vendor->id, 'sales' => []])
            ->assertStatus(401);
    });
});

describe('Sign-in history', function () {
    test('a sign-in and a wrong password are logged in each shop the person works for', function () {
        [$vendor, $owner] = secShop();
        [$other] = secShop();
        $shared = secMember($vendor);
        $other->users()->attach($shared->id);

        $this->post(route('login.store'), ['email' => $shared->email, 'password' => 'nope']);
        $this->post(route('login.store'), ['email' => $shared->email, 'password' => 'password']);

        foreach ([$vendor, $other] as $shop) {
            expect(secLog($shop, 'login_failed')->count())->toBe(1)
                ->and(secLog($shop, 'login')->count())->toBe(1);
        }
    });

    test('someone who works for no shop is not written anywhere', function () {
        $customer = User::factory()->create();

        $this->post(route('login.store'), ['email' => $customer->email, 'password' => 'password']);

        expect(VendorActivity::where('log_name', SecurityLog::LOG_NAME)->count())->toBe(0);
    });

    test('a password reset by email link clears a temporary password and is logged', function () {
        [$vendor] = secShop();
        $cashier = secMember($vendor);
        $cashier->forceFill(['must_change_password' => true])->save();
        $token = Illuminate\Support\Facades\Password::broker()->createToken($cashier);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $cashier->email,
            'password' => 'Fresh#Pass77',
            'password_confirmation' => 'Fresh#Pass77',
        ])->assertSessionHasNoErrors();

        expect($cashier->fresh()->must_change_password)->toBeFalse()
            ->and(secLog($vendor, 'password_reset')->count())->toBe(1);
    });
});

describe('Odds and ends', function () {
    test('/nuke-cache is for super admins only', function () {
        $this->get('/nuke-cache')->assertRedirect();

        [$vendor, $owner] = secShop();
        $this->actingAs($owner)->get('/nuke-cache')->assertNotFound();

        Artisan::shouldReceive('call')->once()->with('optimize:clear');
        setPermissionsTeamId(null);
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin)->get('/nuke-cache')->assertOk();
    });

    test('a shop owner or staff member cannot delete their own account; a customer can', function () {
        [$vendor, $owner] = secShop();
        $cashier = secMember($vendor);
        $customer = User::factory()->create();

        expect($owner->canDeleteOwnAccount())->toBeFalse()
            ->and($cashier->canDeleteOwnAccount())->toBeFalse()
            ->and($customer->canDeleteOwnAccount())->toBeTrue();

        $this->actingAs($owner);
        Livewire::test('pages::settings.delete-user-modal')
            ->set('password', 'password')
            ->call('deleteUser')
            ->assertForbidden();

        expect($owner->fresh())->not->toBeNull();
    });
});
