<?php

use App\Models\DebtToReview;
use App\Models\PosCustomer;
use App\Models\PosCustomerLedgerEntry;
use App\Models\PosSale;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

// Customers are separate per shop. Nothing a till sends may reach, show or
// charge another shop's customer.

function foreignCustomer(string $phone = '08031234567'): PosCustomer
{
    $other = Vendor::create(['user_id' => User::factory()->create()->id, 'name' => 'Rival Store']);

    return PosCustomer::create(['vendor_id' => $other->id, 'name' => 'Not Yours', 'phone' => $phone]);
}

function foreignCustomerSyncPayload(array $ctx, array $sale): array
{
    return [
        'vendor_id' => $ctx['vendor']->id,
        'sales'     => [array_merge([
            'offline_id'      => 'till-'.uniqid(),
            'customer_id'     => null,
            'items'           => [[
                'product_id' => $ctx['product']->id, 'product_name' => 'Credit Widget',
                'unit_price' => 10000.0, 'quantity' => 1, 'total' => 10000.0,
            ]],
            'total'           => 10000.0,
            'vat_amount'      => 0,
            'payment_method'  => 'cash',
            'amount_tendered' => 10000.0,
            'completed_at'    => now()->toDateTimeString(),
            'payments'        => null,
        ], $sale)],
    ];
}

it('searches only this shop\'s customers, by name or by phone', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);
    foreignCustomer('08031230000');

    // A phone search used to fall through an ungrouped orWhere into every shop.
    $this->getJson("/api/pos/customers?vendor_id={$ctx['vendor']->id}&q=0803123")
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.name', 'Ada Obi');

    $this->getJson("/api/pos/customers?vendor_id={$ctx['vendor']->id}&q=Not")
        ->assertOk()
        ->assertJsonCount(0);
});

it('finds a customer by phone typed in international form', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $this->getJson("/api/pos/customers?vendor_id={$ctx['vendor']->id}&q=".urlencode('+234 803 123 4567'))
        ->assertOk()
        ->assertJsonPath('0.id', $ctx['customer']->id);
});

it('hides customers switched off from the till', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);
    $ctx['customer']->update(['is_active' => false]);

    $this->getJson("/api/pos/customers?vendor_id={$ctx['vendor']->id}&q=Ada")->assertOk()->assertJsonCount(0);
});

it('returns the existing customer when the till adds a number it already has, in any format', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $this->postJson('/api/pos/customers', [
        'vendor_id' => $ctx['vendor']->id, 'name' => 'Ada again', 'phone' => '+2348031234567',
    ])->assertOk()->assertJsonPath('id', $ctx['customer']->id);

    expect(PosCustomer::where('vendor_id', $ctx['vendor']->id)->count())->toBe(1);
});

it('brings a deleted customer back when the till adds their number', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);
    $ctx['customer']->delete();

    $this->postJson('/api/pos/customers', [
        'vendor_id' => $ctx['vendor']->id, 'name' => 'Ada', 'phone' => '0803 123 4567',
    ])->assertOk()->assertJsonPath('id', $ctx['customer']->id);

    expect($ctx['customer']->fresh()->trashed())->toBeFalse();
});

it('adds a new customer with the phone saved in the standard form, and refuses a number it cannot read', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $this->postJson('/api/pos/customers', [
        'vendor_id' => $ctx['vendor']->id, 'name' => 'Bola', 'phone' => '+234 805 987 6543',
    ])->assertCreated()->assertJsonPath('phone', '08059876543');

    $this->postJson('/api/pos/customers', [
        'vendor_id' => $ctx['vendor']->id, 'name' => 'Short', 'phone' => '0805',
    ])->assertUnprocessable()->assertJsonValidationErrors('phone');
});

it('does not reuse another shop\'s customer when the till adds the same number', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);
    $theirs = foreignCustomer('08059876543');

    $response = $this->postJson('/api/pos/customers', [
        'vendor_id' => $ctx['vendor']->id, 'name' => 'Bola', 'phone' => '08059876543',
    ])->assertCreated();

    expect($response->json('id'))->not->toBe($theirs->id)
        ->and($response->json('vendor_id'))->toBe($ctx['vendor']->id);
});

it('refuses a sale attached to another shop\'s customer', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);
    $theirs = foreignCustomer();

    $this->postJson('/api/pos/sales', debtSalePayload($ctx, ['customer_id' => $theirs->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('customer_id');

    // Above all, no debt lands on a stranger's ledger.
    expect(PosSale::count())->toBe(0)
        ->and(PosCustomerLedgerEntry::count())->toBe(0);
});

it('syncs an offline cash sale without a foreign customer rather than losing it', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);
    $theirs = foreignCustomer();

    $this->postJson('/api/pos/sync', foreignCustomerSyncPayload($ctx, ['customer_id' => $theirs->id]))
        ->assertOk()
        ->assertJsonPath('results.0.status', 'synced');

    expect(PosSale::firstOrFail()->customer_id)->toBeNull();
});

it('keeps a credit sale naming a foreign customer for review, charging nobody', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);
    $theirs = foreignCustomer();
    $payload = foreignCustomerSyncPayload($ctx, [
        'customer_id' => $theirs->id, 'payment_method' => 'debt', 'amount_tendered' => 0,
    ]);

    $this->postJson('/api/pos/sync', $payload)->assertOk()->assertJsonPath('results.0.status', 'synced');
    $this->postJson('/api/pos/sync', $payload)->assertOk()->assertJsonPath('results.0.status', 'duplicate');

    expect(PosSale::sole()->customer_id)->toBeNull()
        ->and((float) DebtToReview::sole()->amount)->toBe(10000.0)
        ->and(DebtToReview::sole()->vendor_id)->toBe($ctx['vendor']->id)
        ->and(PosCustomerLedgerEntry::count())->toBe(0)
        ->and(PosCustomer::where('name', 'Unknown customer')->exists())->toBeFalse();
});
