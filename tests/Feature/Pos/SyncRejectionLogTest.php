<?php

// Phase 1 of the monthly store statement: offline sales the server refuses are
// remembered on the server, and only the right people see them.

use App\Filament\Vendor\Resources\SyncRejections\Pages\ListSyncRejections;
use App\Filament\Vendor\Resources\SyncRejections\SyncRejectionResource;
use App\Models\PosSale;
use App\Models\PosSyncRejection;
use App\Models\Store;
use App\Models\User;
use App\Services\VendorRoles;
use Database\Seeders\VendorPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function p1SyncBody(array $ctx, string $offlineId, array $extra = []): array
{
    return [
        'vendor_id' => $ctx['vendor']->id,
        'sales' => [array_merge(debtSalePayload($ctx, [
            'customer_id' => null,
            'payment_method' => 'cash',
            'amount_tendered' => 10000,
            'total' => 10000,
            'store_id' => $ctx['store']->id,
        ]), [
            'offline_id' => $offlineId,
            'completed_at' => '2026-11-05T09:15:00Z',
        ], $extra)],
    ];
}

function p1SyncPanel(array $ctx, User $user): void
{
    (new VendorPermissionsSeeder)->run();
    VendorRoles::seedFor($ctx['vendor']);
    setPermissionsTeamId($ctx['vendor']->id);
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($ctx['vendor']);
}

function p1SyncStaff(array $ctx, array $permissions, ?Store $store = null): User
{
    // Permissions only exist as rows once the seeder has run, as in production.
    (new VendorPermissionsSeeder)->run();

    $user = User::factory()->create();
    $user->stores()->attach(($store ?? $ctx['store'])->id);
    $ctx['vendor']->users()->syncWithoutDetaching([$user->id]);
    setPermissionsTeamId($ctx['vendor']->id);

    foreach ($permissions as $permission) {
        $user->givePermissionTo($permission);
    }

    return $user;
}

it('stores a refused offline sale with the till copy, user, branch and reason', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $this->postJson('/api/pos/sync', p1SyncBody($ctx, 'till-refused-1', ['public_token' => 'not a token!']))
        ->assertOk()
        ->assertJsonPath('results.0.status', 'rejected');

    $row = PosSyncRejection::sole();

    expect($row->vendor_id)->toBe($ctx['vendor']->id)
        ->and($row->store_id)->toBe($ctx['store']->id)
        ->and($row->user_id)->toBe($ctx['owner']->id)
        ->and($row->offline_id)->toBe('till-refused-1')
        ->and($row->status)->toBe('rejected')
        ->and($row->reason)->toContain('malformed')
        ->and((float) $row->total)->toBe(10000.0)
        ->and($row->sale_completed_at->toIso8601ZuluString())->toBe('2026-11-05T09:15:00Z')
        ->and($row->payload['items'][0]['product_name'])->toBe('Credit Widget')
        ->and($row->attempts)->toBe(1)
        ->and($row->isOutstanding())->toBeTrue()
        ->and(PosSale::count())->toBe(0);
});

it('counts a retry of the same refused sale on the same row', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);
    $body = p1SyncBody($ctx, 'till-refused-2', ['public_token' => 'not a token!']);

    $this->postJson('/api/pos/sync', $body)->assertOk();
    $this->postJson('/api/pos/sync', $body)->assertOk();

    expect(PosSyncRejection::count())->toBe(1)
        ->and(PosSyncRejection::sole()->attempts)->toBe(2);
});

it('marks a refused sale as got in once it later syncs', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $this->postJson('/api/pos/sync', p1SyncBody($ctx, 'till-refused-3', ['public_token' => 'not a token!']))->assertOk();
    $this->postJson('/api/pos/sync', p1SyncBody($ctx, 'till-refused-3', ['public_token' => 'Hh1jJj2kKk3lLl4M']))
        ->assertOk()
        ->assertJsonPath('results.0.status', 'synced');

    $row = PosSyncRejection::sole();

    expect($row->isOutstanding())->toBeFalse()
        ->and($row->pos_sale_id)->toBe(PosSale::sole()->id);
});

it('records nothing for sales that sync first time', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $this->postJson('/api/pos/sync', p1SyncBody($ctx, 'till-fine'))->assertOk()->assertJsonPath('results.0.status', 'synced');

    expect(PosSyncRejection::count())->toBe(0);
});

it('keeps a branch id from another business off the row', function () {
    $ctx = debtTenderContext();
    $elsewhere = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $this->postJson('/api/pos/sync', p1SyncBody($ctx, 'till-stray', [
        'store_id' => $elsewhere['store']->id,
        'public_token' => 'not a token!',
    ]))->assertOk();

    expect(PosSyncRejection::sole()->store_id)->toBeNull();
});

it('lets the owner and a permitted manager see the list, and not a cashier', function () {
    $ctx = debtTenderContext();

    p1SyncPanel($ctx, $ctx['owner']);
    expect(SyncRejectionResource::canAccess())->toBeTrue();

    $manager = p1SyncStaff($ctx, ['view_sync_rejections']);
    p1SyncPanel($ctx, $manager);
    expect(SyncRejectionResource::canAccess())->toBeTrue();

    $cashier = p1SyncStaff($ctx, ['access_pos', 'view_sales_history']);
    p1SyncPanel($ctx, $cashier);
    expect(SyncRejectionResource::canAccess())->toBeFalse()
        ->and(SyncRejectionResource::shouldRegisterNavigation())->toBeFalse();
});

it('refuses the list by direct address to someone without the permission', function () {
    $ctx = debtTenderContext();
    $cashier = p1SyncStaff($ctx, ['access_pos']);
    p1SyncPanel($ctx, $cashier);

    $url = SyncRejectionResource::getUrl('index', tenant: $ctx['vendor']);

    expect($this->actingAs($cashier)->get($url)->isOk())->toBeFalse();

    // The same address works for the owner, so the refusal above is the gate
    // and not a broken URL.
    $this->actingAs($ctx['owner'])->get($url)->assertOk()->assertSee('Refused offline sales');
});

it('shows a manager only the branches they work at', function () {
    $ctx = debtTenderContext();
    $other = Store::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Second', 'slug' => 'second']);

    $mine = PosSyncRejection::create([
        'vendor_id' => $ctx['vendor']->id, 'store_id' => $ctx['store']->id, 'offline_id' => 'a',
        'status' => 'rejected', 'payload' => [], 'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);
    $theirs = PosSyncRejection::create([
        'vendor_id' => $ctx['vendor']->id, 'store_id' => $other->id, 'offline_id' => 'b',
        'status' => 'rejected', 'payload' => [], 'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);
    $unplaced = PosSyncRejection::create([
        'vendor_id' => $ctx['vendor']->id, 'store_id' => null, 'offline_id' => 'c',
        'status' => 'error', 'payload' => [], 'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);

    $manager = p1SyncStaff($ctx, ['view_sync_rejections']);
    p1SyncPanel($ctx, $manager);

    Livewire::test(ListSyncRejections::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$theirs, $unplaced]);

    p1SyncPanel($ctx, $ctx['owner']);

    Livewire::test(ListSyncRejections::class)
        ->assertCanSeeTableRecords([$mine, $theirs, $unplaced]);
});
