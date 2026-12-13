<?php

// Phase 1 of the monthly store statement: expected cash must agree with the
// cash-up about debt repaid at the till and about change on split sales, and
// cash repaid outside a till must be visible rather than vanish.

use App\Actions\Pos\RecordCustomerPaymentAction;
use App\Actions\Pos\RecordDebtRepaymentAction;
use App\Models\PosSalePayment;
use App\Models\User;
use App\Services\Cash\CashDrawer;
use App\Services\Cash\StoreReconciliation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

uses(RefreshDatabase::class);

function p1ExpectedCash(array $ctx): array
{
    return app(StoreReconciliation::class)->forStore($ctx['store'], now()->subMonth(), now()->addDay())['cash'];
}

test('debt repaid in cash at the till is expected back, like a cash sale', function () {
    $ctx = repaymentContext(20000);
    $cashier = User::factory()->create(['name' => 'Nkechi']);

    cashSale($ctx['vendor'], $ctx['store'], $cashier->id, ['total' => 50000]);

    app(RecordDebtRepaymentAction::class)->execute(
        customer: $ctx['customer'],
        amount: 8000,
        method: 'cash',
        collectedBy: $cashier,
        storeId: $ctx['store']->id,
    );

    $cash = p1ExpectedCash($ctx);

    expect($cash['takings'])->toBe(58000.0)
        ->and($cash['expected'])->toBe(58000.0)
        ->and($cash['till_debt_repayments'])->toBe(8000.0)
        // The person balance agrees with the branch figure.
        ->and(CashDrawer::expectedFrom($ctx['vendor']->id, $ctx['store']->id, $cashier->id))->toBe(58000.0);
});

test('debt repaid by card or transfer at the till is not expected back in cash', function () {
    $ctx = repaymentContext(20000);
    \App\Models\FinancialAccount::create([
        'vendor_id' => $ctx['vendor']->id, 'name' => 'Bank', 'type' => 'bank',
        'opening_balance' => 0, 'is_active' => true,
    ]);
    $cashier = User::factory()->create();

    app(RecordDebtRepaymentAction::class)->execute(
        customer: $ctx['customer'], amount: 5000, method: 'bank_transfer',
        collectedBy: $cashier, storeId: $ctx['store']->id,
    );

    expect(p1ExpectedCash($ctx)['expected'])->toBe(0.0);
});

test('someone who only collected a repayment still shows among the people holding cash', function () {
    $ctx = repaymentContext(20000);
    $collector = User::factory()->create(['name' => 'Bisi']);

    app(RecordDebtRepaymentAction::class)->execute(
        customer: $ctx['customer'], amount: 3000, method: 'cash',
        collectedBy: $collector, storeId: $ctx['store']->id,
    );

    $people = CashDrawer::cashiersAt($ctx['vendor']->id, $ctx['store']->id, now()->subDay(), now()->addDay());

    expect($people->firstWhere('user_id', $collector->id)['collected'] ?? null)->toBe(3000.0);
});

test('a repayment recorded on the Customer Debts screen stays out of expected cash but is reported per person', function () {
    $ctx = repaymentContext(20000);
    $manager = User::factory()->create(['name' => 'Emeka']);

    app(RecordCustomerPaymentAction::class)->execute(
        customer: $ctx['customer'],
        amount: 6000,
        collectedBy: $manager,
        storeId: $ctx['store']->id,
    );

    $cash = p1ExpectedCash($ctx);

    expect($cash['expected'])->toBe(0.0)
        ->and($cash['repaid_outside_till_total'])->toBe(6000.0)
        ->and($cash['repaid_outside_till'])->toHaveCount(1)
        ->and($cash['repaid_outside_till'][0])->toMatchArray([
            'user_id' => $manager->id,
            'name' => 'Emeka',
            'amount' => 6000.0,
            'entries' => 1,
            'source' => 'customer_debts_screen',
        ]);
});

test('a till repayment is never also counted as outside the till', function () {
    $ctx = repaymentContext(20000);
    $cashier = User::factory()->create();

    app(RecordDebtRepaymentAction::class)->execute(
        customer: $ctx['customer'], amount: 4000, method: 'cash',
        collectedBy: $cashier, storeId: $ctx['store']->id,
    );

    expect(p1ExpectedCash($ctx)['repaid_outside_till_total'])->toBe(0.0);
});

test('change on a split sale with two cash legs comes off once, not twice', function () {
    $ctx = repaymentContext(0);
    $cashier = User::factory()->create();

    // N10,000 owed; paid N6,000 + N6,000 cash and N1,000 card = N13,000; N3,000 change.
    $sale = cashSale($ctx['vendor'], $ctx['store'], $cashier->id, [
        'total' => 10000, 'payment_method' => 'split', 'amount_tendered' => 13000, 'change_given' => 3000,
    ]);
    PosSalePayment::create(['pos_sale_id' => $sale->id, 'method' => 'cash', 'amount' => 6000]);
    PosSalePayment::create(['pos_sale_id' => $sale->id, 'method' => 'cash', 'amount' => 6000]);
    PosSalePayment::create(['pos_sale_id' => $sale->id, 'method' => 'card', 'amount' => 1000]);

    // 12,000 in cash, 3,000 handed back: 9,000 stayed in the drawer.
    expect(p1ExpectedCash($ctx)['expected'])->toBe(9000.0);
});

test('a repayment is filed on its Lagos trading day at the window edges', function () {
    $ctx = repaymentContext(20000);
    $cashier = User::factory()->create();

    Carbon::setTestNow('2026-11-30 23:30:00'); // 00:30 on 1 Dec in Lagos
    app(RecordDebtRepaymentAction::class)->execute(
        customer: $ctx['customer'], amount: 2000, method: 'cash',
        collectedBy: $cashier, storeId: $ctx['store']->id,
    );
    Carbon::setTestNow();

    // November, as ReportPeriod builds it: 1 Nov 00:00 to 30 Nov 23:59:59 Lagos.
    $november = CashDrawer::tillDebtRepaymentsIn(
        $ctx['vendor']->id, $ctx['store']->id, null,
        Carbon::parse('2026-10-31 23:00:00'), Carbon::parse('2026-11-30 22:59:59'),
    );
    $december = CashDrawer::tillDebtRepaymentsIn(
        $ctx['vendor']->id, $ctx['store']->id, null,
        Carbon::parse('2026-11-30 23:00:00'), Carbon::parse('2026-12-31 22:59:59'),
    );

    expect($november)->toBe(0.0)->and($december)->toBe(2000.0);
});
