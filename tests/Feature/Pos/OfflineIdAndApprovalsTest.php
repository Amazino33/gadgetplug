<?php

use App\Actions\Pos\RecordSaleReversalAction;
use App\Models\Category;
use App\Models\PosSale;
use App\Models\PosSaleReversal;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Pos\DiscountApproval;
use App\Services\VendorRoles;
use Carbon\CarbonImmutable;
use Database\Seeders\VendorPermissionsSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;

function phase0Vendor(string $name = 'Phase0 Store'): array
{
    (new VendorPermissionsSeeder)->run();

    $owner = User::factory()->create(['pos_pin' => Hash::make('4321')]);
    $vendor = Vendor::create(['user_id' => $owner->id, 'name' => $name.' '.uniqid()]);
    $category = Category::firstOrCreate(['name' => 'Phase0 Category']);
    $product = Product::create([
        'vendor_id' => $vendor->id,
        'category_id' => $category->id,
        'name' => 'Phase0 Product',
        'price' => 3000,
        // A cost gives the price room to be discounted above the floor.
        'cost_price' => 1000,
        'stock_quantity' => 50,
        'status' => 'published',
    ]);

    return compact('owner', 'vendor', 'product');
}

function phase0Line(array $ctx, int $qty = 1): array
{
    return [
        'product_id' => $ctx['product']->id,
        'product_name' => 'Phase0 Product',
        'unit_price' => 3000,
        'quantity' => $qty,
        'total' => 3000 * $qty,
    ];
}

function phase0Sync(array $ctx, string $offlineId, array $over = []): array
{
    return array_merge([
        'offline_id' => $offlineId,
        'items' => [phase0Line($ctx)],
        'payment_method' => 'cash',
        'subtotal' => 3000,
        'total' => 3000,
        'vat_amount' => 0,
        'amount_tendered' => 3000,
        'completed_at' => now()->toIso8601String(),
    ], $over);
}

function phase0Approval(array $ctx, string $checkoutId, string $type, float $value): array
{
    return test()->postJson('/api/pos/discounts/approve', [
        'vendor_id' => $ctx['vendor']->id,
        'manager_pin' => '4321',
        'discount_amount' => $type === 'fixed' ? $value : 3000 * $value / 100,
        'discount_type' => $type,
        'offline_id' => $checkoutId,
        'discount_value' => $value,
    ])->assertOk()->json();
}

// ── Duplicate-sale identity ──────────────────────────────────────────────────

test('a checkout id another vendor already used is a new sale here, not a replay of theirs', function () {
    $a = phase0Vendor('Vendor A');
    $b = phase0Vendor('Vendor B');

    Sanctum::actingAs($a['owner']);
    $this->postJson('/api/pos/sales', ['vendor_id' => $a['vendor']->id, 'offline_id' => 'OFF-shared', 'items' => [phase0Line($a)], 'payment_method' => 'cash', 'vat_rate' => 0])
        ->assertCreated();

    Sanctum::actingAs($b['owner']);
    $response = $this->postJson('/api/pos/sales', ['vendor_id' => $b['vendor']->id, 'offline_id' => 'OFF-shared', 'items' => [phase0Line($b)], 'payment_method' => 'cash', 'vat_rate' => 0]);

    $response->assertCreated()->assertJsonPath('vendor_id', $b['vendor']->id);

    expect(PosSale::where('offline_id', 'OFF-shared')->count())->toBe(2)
        ->and($b['product']->fresh()->stock_quantity)->toBe(49);
});

test('a new sale whose short reference collides with another sale is still recorded, under another reference', function () {
    $a = phase0Vendor('Vendor A');
    $b = phase0Vendor('Vendor B');

    // Another vendor's sale that happens to hold the label this checkout id
    // derives to — the collision that used to swallow the new sale.
    $taken = PosSale::create([
        'reference' => PosSale::legacyReference('OFF-new-checkout'),
        'offline_id' => 'OFF-something-else',
        'vendor_id' => $a['vendor']->id,
        'cashier_id' => $a['owner']->id,
        'subtotal' => 100, 'total' => 100, 'payment_method' => 'cash', 'status' => 'completed', 'completed_at' => now(),
    ]);

    Sanctum::actingAs($b['owner']);
    $this->postJson('/api/pos/sync', ['vendor_id' => $b['vendor']->id, 'sales' => [phase0Sync($b, 'OFF-new-checkout')]])
        ->assertOk()
        ->assertJsonPath('results.0.status', 'synced');

    $saved = PosSale::where('vendor_id', $b['vendor']->id)->sole();

    expect($saved->offline_id)->toBe('OFF-new-checkout')
        ->and($saved->reference)->not->toBe($taken->reference)
        ->and($saved->reference)->toStartWith('POS-');
});

test('the sync recognises a replay by vendor and checkout id', function () {
    $ctx = phase0Vendor();
    Sanctum::actingAs($ctx['owner']);

    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [phase0Sync($ctx, 'OFF-replay')]])
        ->assertJsonPath('results.0.status', 'synced');

    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [phase0Sync($ctx, 'OFF-replay')]])
        ->assertJsonPath('results.0.status', 'duplicate');

    expect(PosSale::count())->toBe(1)
        ->and($ctx['product']->fresh()->stock_quantity)->toBe(49);
});

test('a recent sale saved before offline ids were stored is still recognised as a replay', function () {
    $ctx = phase0Vendor();

    PosSale::create([
        'reference' => PosSale::legacyReference('OFF-old-till'),
        'vendor_id' => $ctx['vendor']->id,
        'cashier_id' => $ctx['owner']->id,
        'subtotal' => 3000, 'total' => 3000, 'payment_method' => 'cash', 'status' => 'completed', 'completed_at' => now(),
    ]);

    Sanctum::actingAs($ctx['owner']);
    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [phase0Sync($ctx, 'OFF-old-till')]])
        ->assertJsonPath('results.0.status', 'duplicate');

    expect(PosSale::count())->toBe(1);
});

test('an old pre-offline-id sale cannot swallow a new sale once the replay window has passed', function () {
    $ctx = phase0Vendor();

    $old = PosSale::create([
        'reference' => PosSale::legacyReference('OFF-much-later'),
        'vendor_id' => $ctx['vendor']->id,
        'cashier_id' => $ctx['owner']->id,
        'subtotal' => 3000, 'total' => 3000, 'payment_method' => 'cash', 'status' => 'completed', 'completed_at' => now()->subMonth(),
    ]);
    $old->forceFill(['created_at' => now()->subDays(PosSale::LEGACY_REPLAY_DAYS + 1)])->saveQuietly();

    Sanctum::actingAs($ctx['owner']);
    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [phase0Sync($ctx, 'OFF-much-later')]])
        ->assertJsonPath('results.0.status', 'synced');

    expect(PosSale::count())->toBe(2);
});

// ── Discount approval ────────────────────────────────────────────────────────

test('a discount approved by PIN is saved with the approver read from the signed approval', function () {
    $ctx = phase0Vendor();
    Sanctum::actingAs($ctx['owner']);

    $approval = phase0Approval($ctx, 'OFF-disc-1', 'fixed', 500);

    expect($approval['approval'])->toBeString();

    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [phase0Sync($ctx, 'OFF-disc-1', [
        'total' => 2500, 'discount_amount' => 500, 'amount_tendered' => 2500,
        'discount_approval' => $approval['approval'],
        // Whatever the till claims is ignored.
        'discount_approved_by' => 999999,
    ])]])->assertJsonPath('results.0.status', 'synced');

    expect(PosSale::sole()->discount_approved_by)->toBe($ctx['owner']->id);
});

test('an inventory manager of this vendor can approve with their PIN, and one of another vendor cannot', function () {
    $ctx = phase0Vendor();
    $other = phase0Vendor('Other');

    VendorRoles::seedFor($ctx['vendor']);
    VendorRoles::seedFor($other['vendor']);

    $manager = User::factory()->create(['pos_pin' => Hash::make('7788')]);
    setPermissionsTeamId($other['vendor']->id);
    $manager->assignRole('inventory_manager');
    // Whatever team happens to be current must not decide whose manager this is.
    setPermissionsTeamId(null);

    Sanctum::actingAs($ctx['owner']);
    $ask = fn (array $vendorCtx) => $this->postJson('/api/pos/discounts/approve', [
        'vendor_id' => $vendorCtx['vendor']->id,
        'manager_pin' => '7788',
        'discount_amount' => 100,
        'discount_type' => 'fixed',
        'offline_id' => 'OFF-mgr',
        'discount_value' => 100,
    ]);

    $ask($ctx)->assertUnauthorized();

    Sanctum::actingAs($other['owner']);
    $ask($other)->assertOk()->assertJsonPath('approved_by', $manager->id);
});

test('the online sale path verifies the approval too', function () {
    $ctx = phase0Vendor();
    Sanctum::actingAs($ctx['owner']);

    $approval = phase0Approval($ctx, 'OFF-online-disc', 'fixed', 300);
    $payload = ['vendor_id' => $ctx['vendor']->id, 'items' => [phase0Line($ctx)], 'payment_method' => 'cash', 'vat_rate' => 0, 'discount_amount' => 300, 'discount_type' => 'fixed'];

    $this->postJson('/api/pos/sales', $payload + ['offline_id' => 'OFF-online-bad', 'discount_approval' => $approval['approval']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('discount_approval');

    $this->postJson('/api/pos/sales', $payload + ['offline_id' => 'OFF-online-disc', 'discount_approval' => $approval['approval']])
        ->assertCreated()
        ->assertJsonPath('discount_approved_by', $ctx['owner']->id);
});

test('a discounted sale is refused when its approval is missing, forged or for something else', function (Closure $tamper) {
    $ctx = phase0Vendor();
    $other = phase0Vendor('Other');
    Sanctum::actingAs($ctx['owner']);

    $sale = $tamper($ctx, $other);

    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [$sale]])
        ->assertJsonPath('results.0.status', 'rejected');

    expect(PosSale::count())->toBe(0);
})->with([
    'no approval' => [fn ($ctx) => phase0Sync($ctx, 'OFF-x', ['total' => 2500, 'discount_amount' => 500, 'discount_approval' => null])],
    'forged signature' => [function ($ctx) {
        $token = phase0Approval($ctx, 'OFF-x', 'fixed', 500)['approval'];

        return phase0Sync($ctx, 'OFF-x', ['total' => 2500, 'discount_amount' => 500, 'discount_approval' => substr($token, 0, -2).'xx']);
    }],
    'another checkout' => [fn ($ctx) => phase0Sync($ctx, 'OFF-x', [
        'total' => 2500, 'discount_amount' => 500,
        'discount_approval' => phase0Approval($ctx, 'OFF-y', 'fixed', 500)['approval'],
    ])],
    'another vendor' => [function ($ctx, $other) {
        $token = app(DiscountApproval::class)->issue($other['vendor']->id, 'OFF-x', $other['owner']->id, 'fixed', 500)['token'];

        return phase0Sync($ctx, 'OFF-x', ['total' => 2500, 'discount_amount' => 500, 'discount_approval' => $token]);
    }],
    'a bigger discount than approved' => [fn ($ctx) => phase0Sync($ctx, 'OFF-x', [
        'total' => 2000, 'discount_amount' => 1000,
        'discount_approval' => phase0Approval($ctx, 'OFF-x', 'fixed', 500)['approval'],
    ])],
]);

test('a percentage approval covers up to that percentage of the goods', function () {
    $ctx = phase0Vendor();
    Sanctum::actingAs($ctx['owner']);

    $token = phase0Approval($ctx, 'OFF-pct', 'percentage', 10)['approval'];

    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [
        phase0Sync($ctx, 'OFF-pct', ['total' => 2700, 'discount_amount' => 300, 'discount_approval' => $token]),
    ]])->assertJsonPath('results.0.status', 'synced');

    $over = phase0Approval($ctx, 'OFF-pct-over', 'percentage', 10)['approval'];

    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [
        phase0Sync($ctx, 'OFF-pct-over', ['total' => 2600, 'discount_amount' => 400, 'discount_approval' => $over]),
    ]])->assertJsonPath('results.0.status', 'rejected');
});

test('an approval used on a sale rung after it expired is refused, even if the sale syncs much later', function () {
    $ctx = phase0Vendor();
    Sanctum::actingAs($ctx['owner']);

    $issuedAt = CarbonImmutable::parse('2026-11-02 09:00', 'UTC');
    CarbonImmutable::setTestNow($issuedAt);
    Carbon::setTestNow($issuedAt);
    $token = phase0Approval($ctx, 'OFF-late', 'fixed', 500)['approval'];
    $token2 = phase0Approval($ctx, 'OFF-in-time', 'fixed', 500)['approval'];

    // Syncs the next day; only when it was rung matters.
    CarbonImmutable::setTestNow($issuedAt->addDay());
    Carbon::setTestNow($issuedAt->addDay());

    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [
        phase0Sync($ctx, 'OFF-late', ['total' => 2500, 'discount_amount' => 500, 'discount_approval' => $token,
            'completed_at' => $issuedAt->addMinutes(DiscountApproval::TTL_MINUTES + 10)->toIso8601String()]),
        phase0Sync($ctx, 'OFF-in-time', ['total' => 2500, 'discount_amount' => 500, 'discount_approval' => $token2,
            'completed_at' => $issuedAt->addMinutes(5)->toIso8601String()]),
    ]])
        ->assertJsonPath('results.0.status', 'rejected')
        ->assertJsonPath('results.1.status', 'synced');

    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
});

test('during the grace window a till without the approval field still syncs, with no approver and a logged warning', function () {
    config(['pos.legacy_discount_until' => now()->addDays(7)->toDateString()]);
    $ctx = phase0Vendor();
    Sanctum::actingAs($ctx['owner']);

    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [
        phase0Sync($ctx, 'OFF-legacy', ['total' => 2500, 'discount_amount' => 500, 'discount_approved_by' => $ctx['owner']->id]),
    ]])->assertJsonPath('results.0.status', 'synced');

    $sale = PosSale::sole();

    expect($sale->discount_approved_by)->toBeNull()
        ->and(Activity::where('subject_id', $sale->id)->where('description', 'like', '%without a verified manager approval%')->exists())->toBeTrue();
});

test('after the grace window a till without the approval field is refused', function () {
    config(['pos.legacy_discount_until' => now()->subDay()->toDateString()]);
    $ctx = phase0Vendor();
    Sanctum::actingAs($ctx['owner']);

    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [
        phase0Sync($ctx, 'OFF-too-late', ['total' => 2500, 'discount_amount' => 500, 'discount_approved_by' => $ctx['owner']->id]),
    ]])->assertJsonPath('results.0.status', 'rejected');
});

test('a sale with no discount needs no approval', function () {
    $ctx = phase0Vendor();
    Sanctum::actingAs($ctx['owner']);

    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [
        phase0Sync($ctx, 'OFF-plain', ['discount_approval' => null]),
    ]])->assertJsonPath('results.0.status', 'synced');
});

// ── Void reason ──────────────────────────────────────────────────────────────

test('voiding from the till needs a reason of at least three characters', function () {
    $ctx = phase0Vendor();
    Sanctum::actingAs($ctx['owner']);

    $sale = $this->postJson('/api/pos/sales', ['vendor_id' => $ctx['vendor']->id, 'items' => [phase0Line($ctx)], 'payment_method' => 'cash', 'vat_rate' => 0])->json();

    $this->postJson("/api/pos/sales/{$sale['id']}/void")->assertJsonValidationErrors('reason');
    $this->postJson("/api/pos/sales/{$sale['id']}/void", ['reason' => 'ab'])->assertJsonValidationErrors('reason');

    expect(PosSale::find($sale['id'])->status)->toBe('completed');

    $this->postJson("/api/pos/sales/{$sale['id']}/void", ['reason' => 'Rung twice'])->assertSuccessful();

    expect(PosSale::find($sale['id'])->status)->toBe('voided')
        ->and(PosSaleReversal::where('pos_sale_id', $sale['id'])->value('reason'))->toBe('Rung twice')
        ->and(PosSaleReversal::where('reason', 'No reason given')->exists())->toBeFalse();
});

test('a void reason of blanks around two letters is not a reason', function () {
    $ctx = phase0Vendor();
    $sale = PosSale::create([
        'reference' => 'POS-VOIDRSN1',
        'vendor_id' => $ctx['vendor']->id,
        'cashier_id' => $ctx['owner']->id,
        'subtotal' => 100, 'total' => 100, 'payment_method' => 'cash', 'status' => 'completed', 'completed_at' => now(),
    ]);

    expect(fn () => app(RecordSaleReversalAction::class)->void($sale, $ctx['owner'], '   ab  '))
        ->toThrow(RuntimeException::class);
});
