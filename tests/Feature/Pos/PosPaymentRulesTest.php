<?php

use App\Filament\Vendor\Pages\StoreProfile;
use App\Models\PosCustomer;
use App\Models\PosCustomerLedgerEntry;
use App\Models\PosSale;
use App\Models\PosSalePayment;
use App\Services\Cash\CashUpExpectation;
use App\Services\Pos\CustomerDebtService;
use App\Support\Pos\BusinessDate;
use App\Support\Pos\TillProfile;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/** A sale as a till queues it. */
function queuedSale(array $ctx, array $over = []): array
{
    return [
        'vendor_id' => $ctx['vendor']->id,
        'sales'     => [array_merge([
            'offline_id'      => 'till-pay-0001',
            'customer_id'     => null,
            'items'           => [[
                'product_id' => $ctx['product']->id, 'product_name' => 'Credit Widget',
                'unit_price' => 10000.0, 'quantity' => 1, 'total' => 10000.0,
            ]],
            'total'           => 10000.0,
            'vat_amount'      => 0,
            'payment_method'  => 'cash',
            'amount_tendered' => 10000.0,
            'completed_at'    => now()->subMinutes(5)->toIso8601String(),
            'payments'        => null,
        ], $over)],
    ];
}

/** @param  array<string, float>  $parts */
function splitInto(array $parts, array $over = []): array
{
    return array_merge([
        'payment_method'  => 'split',
        'amount_tendered' => array_sum($parts),
        'payments'        => collect($parts)->map(fn ($amount, $method) => compact('method', 'amount'))->values()->all(),
    ], $over);
}

it('takes cash and POS together with no customer', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $this->postJson('/api/pos/sync', queuedSale($ctx, splitInto(['cash' => 4000, 'card' => 6000])))
        ->assertJsonPath('results.0.status', 'synced');

    expect(PosSalePayment::pluck('amount', 'method')->map(fn ($a) => (float) $a)->all())->toBe(['cash' => 4000.0, 'card' => 6000.0])
        ->and(PosCustomerLedgerEntry::count())->toBe(0);
});

it('refuses payments that do not add up to the total', function (array $parts) {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);
    $over = splitInto($parts, ['customer_id' => $ctx['customer']->id]);

    $this->postJson('/api/pos/sync', queuedSale($ctx, $over))
        ->assertJsonPath('results.0.status', 'rejected')
        ->assertJsonPath('results.0.message', 'The payments on this sale do not add up to its total.');
    $this->postJson('/api/pos/sales', debtSalePayload($ctx, $over))->assertStatus(422)->assertJsonValidationErrors('payments');

    expect(PosSale::count())->toBe(0)
        ->and($ctx['product']->fresh()->stock_quantity)->toEqual(50);
})->with([
    'too little'                => [['cash' => 4000, 'card' => 5000]],
    'too much, none of it cash' => [['card' => 6000, 'debt' => 5000]],
    'over by more than cash'    => [['cash' => 1000, 'card' => 11000]],
]);

it('takes the change on a split out of the cash, and out of the drawer', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $this->postJson('/api/pos/sync', queuedSale($ctx, splitInto(['cash' => 5000, 'card' => 6000])))
        ->assertJsonPath('results.0.status', 'synced');

    $day = app(CashUpExpectation::class)->compute(
        vendorId: $ctx['vendor']->id, storeId: $ctx['store']->id, cashierId: $ctx['owner']->id,
        businessDate: BusinessDate::of(PosSale::first()->completed_at), openingFloat: 0,
    );

    expect((float) PosSale::first()->change_given)->toBe(1000.0)
        ->and($day->expectedCash)->toBe(4000.0)
        ->and($day->expectedTerminal)->toBe(6000.0);
});

it('records a full debt offline to a new customer once, however often it syncs', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $payload = queuedSale($ctx, [
        'payment_method' => 'debt', 'amount_tendered' => 0,
        'customer' => ['client_ref' => 'AbCdEfGh12345678', 'name' => 'Dayo', 'phone' => '08090000001', 'email' => null],
    ]);

    $this->postJson('/api/pos/sync', $payload)->assertJsonPath('results.0.status', 'synced');
    $this->postJson('/api/pos/sync', $payload)->assertJsonPath('results.0.status', 'duplicate');

    $dayo = PosCustomer::where('vendor_id', $ctx['vendor']->id)->where('phone', '08090000001')->sole();

    expect(PosSale::count())->toBe(1)
        ->and(PosCustomerLedgerEntry::count())->toBe(1)
        ->and(app(CustomerDebtService::class)->outstanding($dayo->id))->toBe(10000.0)
        ->and($ctx['product']->fresh()->stock_quantity)->toEqual(49);
});

it('never puts a debt on another shop\'s customer', function () {
    $ctx = debtTenderContext();
    $other = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $this->postJson('/api/pos/sales', debtSalePayload($ctx, ['customer_id' => $other['customer']->id]))->assertStatus(422);
    $this->postJson('/api/pos/sync', queuedSale($ctx, ['payment_method' => 'debt', 'customer_id' => $other['customer']->id]));

    expect(app(CustomerDebtService::class)->outstanding($other['customer']->id))->toBe(0.0);
});

it('counts a debt as a sale but never as money received', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);
    $who = ['customer_id' => $ctx['customer']->id];

    foreach ([
        ['offline_id' => 'a'] + $who + ['payment_method' => 'debt', 'amount_tendered' => 0],
        splitInto(['cash' => 3000, 'card' => 2000, 'bank_transfer' => 1000, 'debt' => 4000], ['offline_id' => 'b'] + $who),
        ['offline_id' => 'c', 'amount_tendered' => 12000],
    ] as $sale) {
        $this->postJson('/api/pos/sync', queuedSale($ctx, $sale))->assertJsonPath('results.0.status', 'synced');
    }

    $day = app(CashUpExpectation::class)->compute(
        vendorId: $ctx['vendor']->id, storeId: $ctx['store']->id, cashierId: $ctx['owner']->id,
        businessDate: BusinessDate::of(PosSale::first()->completed_at), openingFloat: 0,
    );

    expect($day->expectedCash)->toBe(13000.0)
        ->and($day->expectedTerminal)->toBe(3000.0)
        ->and($day->context['gross_sales'])->toBe(30000.0)
        ->and($day->context['debt_rung'])->toBe(14000.0);
});

it('stops credit where the shop has switched it off, but keeps one already made', function () {
    $ctx = debtTenderContext();
    expect(TillProfile::for($ctx['owner'], $ctx['vendor']->fresh())['allow_debt'])->toBeTrue();

    $ctx['vendor']->update(['pos_debt_enabled' => false]);
    Sanctum::actingAs($ctx['owner']);

    expect(TillProfile::for($ctx['owner'], $ctx['vendor']->fresh())['allow_debt'])->toBeFalse();
    $this->postJson('/api/pos/sales', debtSalePayload($ctx))->assertStatus(422)->assertJsonValidationErrors('payment_method');

    $this->postJson('/api/pos/sync', queuedSale($ctx, ['payment_method' => 'debt', 'customer_id' => $ctx['customer']->id]))
        ->assertJsonPath('results.0.status', 'synced');
    expect(app(CustomerDebtService::class)->outstanding($ctx['customer']->id))->toBe(10000.0);
});

it('is switched from the store profile', function () {
    $ctx = debtTenderContext();
    $ctx['vendor']->update(['whatsapp' => '08031234567', 'description' => 'A shop']);
    $this->actingAs($ctx['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($ctx['vendor']->fresh());

    Livewire::test(StoreProfile::class)
        ->assertFormSet(['pos_debt_enabled' => true])
        ->fillForm(['pos_debt_enabled' => false])
        ->call('save')
        ->assertHasNoErrors();

    expect($ctx['vendor']->fresh()->pos_debt_enabled)->toBeFalse();
});

it('shows what was paid and what is owed on the server\'s receipt', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);
    $this->postJson('/api/pos/sync', queuedSale($ctx, splitInto(['cash' => 4000, 'debt' => 6000], ['customer_id' => $ctx['customer']->id])));

    $sale = PosSale::with(['items', 'payments'])->sole();
    $this->actingAs($ctx['owner'])->get(route('pos.receipt', $sale))
        ->assertOk()->assertSee('Ada Obi')->assertSeeInOrder(['Split', 'Cash', '4,000', 'Balance owed', '6,000']);
});
