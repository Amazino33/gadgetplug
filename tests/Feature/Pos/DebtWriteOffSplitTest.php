<?php

// Phase 1 of the monthly store statement: a voided credit sale and a forgiven
// debt are both stored as write-offs, and every total that shows write-offs
// must tell them apart. Stored rows are never changed.

use App\Actions\Pos\ReverseCustomerDebtAction;
use App\Actions\Pos\WriteOffCustomerDebtAction;
use App\Filament\Vendor\Resources\CustomerDebts\CustomerDebtResource;
use App\Models\PosCustomerLedgerEntry;
use App\Models\PosSale;
use App\Models\User;
use App\Services\Pos\CustomerDebtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/** A credit sale rung by the cashier, with the charge the till writes for it. */
function p1CreditSale(array $ctx, User $cashier): PosSale
{
    $sale = PosSale::create([
        'reference' => 'POS-'.Str::random(8),
        'vendor_id' => $ctx['vendor']->id,
        'store_id' => $ctx['store']->id,
        'cashier_id' => $cashier->id,
        'customer_id' => $ctx['customer']->id,
        'subtotal' => 10000, 'discount_amount' => 0, 'vat_amount' => 0, 'total' => 10000,
        'payment_method' => 'debt', 'amount_tendered' => 0, 'change_given' => 0,
        'status' => 'completed', 'completed_at' => now(),
    ]);

    PosCustomerLedgerEntry::create([
        'pos_customer_id' => $ctx['customer']->id,
        'vendor_id' => $ctx['vendor']->id,
        'direction' => PosCustomerLedgerEntry::DIRECTION_CHARGE,
        'amount' => 10000,
        'source_type' => $sale->getMorphClass(),
        'source_id' => $sale->id,
        'store_id' => $ctx['store']->id,
        'created_by' => $cashier->id,
        'occurred_at' => '2026-11-03',
        'description' => "Credit sale {$sale->reference}",
    ]);

    return $sale;
}

/**
 * Sale A voided, sale B forgiven by the owner, sale C still owed. All rung by a
 * cashier: the owner may not forgive credit they granted themselves.
 */
function p1WriteOffStory(): array
{
    $ctx = repaymentContext(0);
    $cashier = User::factory()->create();
    $ctx['vendor']->users()->syncWithoutDetaching([$cashier->id]);

    $voided = p1CreditSale($ctx, $cashier);
    app(ReverseCustomerDebtAction::class)->forVoid($voided);

    p1CreditSale($ctx, $cashier);
    app(WriteOffCustomerDebtAction::class)->execute($ctx['customer'], $ctx['owner'], 'Moved away, not coming back');

    p1CreditSale($ctx, $cashier);

    return $ctx;
}

it('splits the summary into voided sales and real bad debt', function () {
    $ctx = p1WriteOffStory();

    $summary = app(CustomerDebtService::class)->summary($ctx['customer']->id);

    expect($summary['charged'])->toBe(30000.0)
        ->and($summary['written_off'])->toBe(20000.0)
        ->and($summary['written_off_voided_sale'])->toBe(10000.0)
        ->and($summary['written_off_bad_debt'])->toBe(10000.0)
        ->and($summary['outstanding'])->toBe(10000.0);
});

it('gives the same split on its own', function () {
    $ctx = p1WriteOffStory();

    expect(app(CustomerDebtService::class)->writeOffBreakdown($ctx['customer']->id))
        ->toBe(['voided_sale' => 10000.0, 'bad_debt' => 10000.0]);
});

it('splits the debt list totals the same way', function () {
    $ctx = p1WriteOffStory();

    $row = CustomerDebtResource::baseDebtQuery($ctx['vendor']->id)->sole();

    expect(round((float) $row->written_off_amount, 2))->toBe(-20000.0)
        ->and(round((float) $row->voided_sale_written_off_amount, 2))->toBe(-10000.0)
        ->and(round((float) $row->bad_debt_written_off_amount, 2))->toBe(-10000.0);
});

it('tells each stored row what it is without changing it', function () {
    $ctx = p1WriteOffStory();

    $writeOffs = PosCustomerLedgerEntry::where('pos_customer_id', $ctx['customer']->id)
        ->where('direction', PosCustomerLedgerEntry::DIRECTION_WRITEOFF)
        ->orderBy('id')
        ->get();

    expect($writeOffs)->toHaveCount(2)
        ->and($writeOffs[0]->isSaleReversal())->toBeTrue()
        ->and($writeOffs[1]->isSaleReversal())->toBeFalse()
        ->and($writeOffs->every(fn ($entry) => $entry->isWriteoff()))->toBeTrue();
});

it('counts debt cancelled by returned goods as a voided sale, not bad debt', function () {
    $ctx = repaymentContext(10000);

    $entry = PosCustomerLedgerEntry::create([
        'pos_customer_id' => $ctx['customer']->id,
        'vendor_id' => $ctx['vendor']->id,
        'direction' => PosCustomerLedgerEntry::DIRECTION_WRITEOFF,
        'amount' => -4000,
        'store_id' => $ctx['store']->id,
        'occurred_at' => '2026-11-04',
        // Exactly the shape ReverseCustomerDebtAction::forReturn() writes.
        'description' => 'Goods returned — RET-ABC against POS-XYZ [return:17]',
    ]);

    expect($entry->isSaleReversal())->toBeTrue()
        ->and(app(CustomerDebtService::class)->writeOffBreakdown($ctx['customer']->id))
        ->toBe(['voided_sale' => 4000.0, 'bad_debt' => 0.0]);
});

// ── Phase 1b: reversals are linked to their sale ────────────────────────────

/** A cash vendor with a cashier and a customer owing on two credit sales. */
function p1bTwoSales(): array
{
    $ctx = repaymentContext(0);
    $cashier = User::factory()->create();
    $ctx['vendor']->users()->syncWithoutDetaching([$cashier->id]);

    return $ctx + [
        'cashier' => $cashier,
        'a' => p1CreditSale($ctx, $cashier),
        'b' => p1CreditSale($ctx, $cashier),
    ];
}

it('links a new void reversal to the sale it cancels', function () {
    $ctx = p1bTwoSales();

    $entry = app(ReverseCustomerDebtAction::class)->forVoid($ctx['a']);

    expect($entry->source_type)->toBe($ctx['a']->getMorphClass())
        ->and((int) $entry->source_id)->toBe($ctx['a']->id)
        ->and($entry->description)->toEndWith('[void]')
        ->and($entry->isSaleReversal())->toBeTrue();
});

it('does not cancel debt twice when the same void is retried', function () {
    $ctx = p1bTwoSales();
    $reverse = app(ReverseCustomerDebtAction::class);

    $first = $reverse->forVoid($ctx['a']);
    $second = $reverse->forVoid($ctx['a']);

    // Sale B is still owed in full: the retry must not eat into it.
    expect($second->id)->toBe($first->id)
        ->and(PosCustomerLedgerEntry::where('direction', 'writeoff')->count())->toBe(1)
        ->and(app(CustomerDebtService::class)->outstanding($ctx['customer']->id))->toBe(10000.0);
});

it('recognises an old unlinked reversal by its tag and sale reference', function () {
    $ctx = p1bTwoSales();

    // Exactly what the action wrote before Phase 1b: tag only, no link.
    $old = PosCustomerLedgerEntry::create([
        'pos_customer_id' => $ctx['customer']->id,
        'vendor_id' => $ctx['vendor']->id,
        'direction' => PosCustomerLedgerEntry::DIRECTION_WRITEOFF,
        'amount' => -10000,
        'store_id' => $ctx['store']->id,
        'occurred_at' => '2026-11-05',
        'description' => "Credit sale voided — {$ctx['a']->reference} [void]",
    ]);

    $retry = app(ReverseCustomerDebtAction::class)->forVoid($ctx['a']);

    expect($retry->id)->toBe($old->id)
        ->and(PosCustomerLedgerEntry::where('direction', 'writeoff')->count())->toBe(1)
        ->and(app(CustomerDebtService::class)->outstanding($ctx['customer']->id))->toBe(10000.0);
});

it('does not mistake another sale old reversal for this one', function () {
    $ctx = p1bTwoSales();

    PosCustomerLedgerEntry::create([
        'pos_customer_id' => $ctx['customer']->id,
        'vendor_id' => $ctx['vendor']->id,
        'direction' => PosCustomerLedgerEntry::DIRECTION_WRITEOFF,
        'amount' => -10000,
        'store_id' => $ctx['store']->id,
        'occurred_at' => '2026-11-05',
        'description' => "Credit sale voided — {$ctx['a']->reference} [void]",
    ]);

    $entry = app(ReverseCustomerDebtAction::class)->forVoid($ctx['b']);

    expect((int) $entry->source_id)->toBe($ctx['b']->id)
        ->and(PosCustomerLedgerEntry::where('direction', 'writeoff')->count())->toBe(2)
        ->and(app(CustomerDebtService::class)->outstanding($ctx['customer']->id))->toBe(0.0);
});

it('splits linked and old tagged reversals the same way', function () {
    $ctx = p1bTwoSales();

    app(ReverseCustomerDebtAction::class)->forVoid($ctx['a']);   // linked
    PosCustomerLedgerEntry::create([                              // old, tag only
        'pos_customer_id' => $ctx['customer']->id,
        'vendor_id' => $ctx['vendor']->id,
        'direction' => PosCustomerLedgerEntry::DIRECTION_WRITEOFF,
        'amount' => -4000,
        'store_id' => $ctx['store']->id,
        'occurred_at' => '2026-11-05',
        'description' => "Credit sale voided — {$ctx['b']->reference} [void]",
    ]);

    $debt = app(CustomerDebtService::class);
    $summary = $debt->summary($ctx['customer']->id);

    expect($debt->writeOffBreakdown($ctx['customer']->id))->toBe(['voided_sale' => 14000.0, 'bad_debt' => 0.0])
        ->and($summary['written_off_voided_sale'])->toBe(14000.0)
        ->and($summary['written_off_bad_debt'])->toBe(0.0);
});
