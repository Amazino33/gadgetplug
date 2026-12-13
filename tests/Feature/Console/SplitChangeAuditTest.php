<?php

// Phase 1b of the monthly store statement: a read-only audit of split sales
// whose cash revenue was posted with the change taken off every cash leg.

use App\Models\FinancialAccount;
use App\Models\PosSale;
use App\Models\PosSalePayment;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/** A split sale of N4,500: two N2,000 cash legs and N1,000 card, N500 change. */
function p1bSplitSale(Vendor $vendor): PosSale
{
    $sale = PosSale::create([
        'reference' => 'POS-'.Str::random(8),
        'vendor_id' => $vendor->id,
        'store_id' => $vendor->defaultStore->id,
        'cashier_id' => $vendor->user_id,
        'subtotal' => 4500, 'discount_amount' => 0, 'vat_amount' => 0, 'total' => 4500,
        'payment_method' => 'split', 'amount_tendered' => 5000, 'change_given' => 500,
        'status' => 'completed', 'completed_at' => '2026-11-10 10:00:00',
    ]);

    PosSalePayment::create(['pos_sale_id' => $sale->id, 'method' => 'cash', 'amount' => 2000]);
    PosSalePayment::create(['pos_sale_id' => $sale->id, 'method' => 'cash', 'amount' => 2000]);
    PosSalePayment::create(['pos_sale_id' => $sale->id, 'method' => 'card', 'amount' => 1000]);

    return $sale;
}

/** Post a cash leg's revenue the way the ledger holds it, at a given amount. */
function p1bPostLeg(FinancialAccount $account, PosSalePayment $leg, float $amount): void
{
    DB::table('financial_ledger_entries')->insert([
        'financial_account_id' => $account->id,
        'direction' => 'in',
        'amount' => $amount,
        'source_type' => $leg->getMorphClass(),
        'source_id' => $leg->id,
        'description' => 'Split payment',
        'occurred_at' => '2026-11-10',
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('reports a sale posted the old way, and not one posted correctly or never posted', function () {
    $vendor = Vendor::create(['user_id' => User::factory()->create()->id, 'name' => 'Audit Shop']);
    $cash = FinancialAccount::create([
        'vendor_id' => $vendor->id, 'name' => 'Cash', 'type' => 'cash', 'opening_balance' => 0, 'is_active' => true,
    ]);

    // Old posting: 500 off each leg, so 1500 + 1500 = 3000 posted; should be 3500.
    $old = p1bSplitSale($vendor);
    foreach ($old->payments()->where('method', 'cash')->get() as $leg) {
        p1bPostLeg($cash, $leg, 1500);
    }

    // New posting: 500 off once, so 1500 + 2000 = 3500. Correct.
    $fixed = p1bSplitSale($vendor);
    [$first, $second] = $fixed->payments()->where('method', 'cash')->orderBy('id')->get()->all();
    p1bPostLeg($cash, $first, 1500);
    p1bPostLeg($cash, $second, 2000);

    // Never posted at all: a different problem, counted apart.
    p1bSplitSale($vendor);

    $before = DB::table('financial_ledger_entries')->count();

    $this->artisan('pos:split-change-audit', ['--list' => true])
        ->expectsOutputToContain('Read-only: nothing is written.')
        ->expectsOutputToContain('1 split sale(s) with two cash legs have no cash revenue posted at all')
        ->expectsOutputToContain($old->reference)
        ->expectsOutputToContain('500.00')
        ->doesntExpectOutputToContain($fixed->reference)
        ->assertSuccessful();

    expect(DB::table('financial_ledger_entries')->count())->toBe($before);
});

it('says so when nothing is affected', function () {
    $this->artisan('pos:split-change-audit')
        ->expectsOutputToContain('No affected split sales found.')
        ->assertSuccessful();
});
