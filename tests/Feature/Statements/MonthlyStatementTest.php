<?php

// Phase 2 of the monthly store statement: the live draft, section by section.

use App\Actions\Inventory\AdjustStockAction;
use App\Models\Category;
use App\Models\DebtToReview;
use App\Models\PosCustomer;
use App\Models\PosCustomerLedgerEntry;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSalePayment;
use App\Models\PosSyncRejection;
use App\Models\PosTillSyncState;
use App\Models\Product;
use App\Models\ProductStoreStock;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Statements\MonthlyStatementBuilder;
use App\Services\Statements\StatementHealthChecks;
use App\Services\Statements\StatementPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

require_once __DIR__.'/../Cash/Helpers.php';

uses(RefreshDatabase::class);

afterEach(fn () => Carbon::setTestNow());

/** A vendor with its default branch, a cashier, and the period under test. */
function p2Shop(): array
{
    $owner = User::factory()->create();
    $vendor = Vendor::create(['user_id' => $owner->id, 'name' => 'Statement Shop '.uniqid()]);
    $store = $vendor->defaultStore;
    $cashier = User::factory()->create(['name' => 'Ngozi']);

    return compact('owner', 'vendor', 'store', 'cashier');
}

function p2Product(array $ctx, string $name = 'Itel A70', int $stock = 0, ?Store $store = null): Product
{
    return Product::create([
        'vendor_id' => $ctx['vendor']->id,
        'store_id' => ($store ?? $ctx['store'])->id,
        'category_id' => Category::create(['name' => 'Phones '.uniqid()])->id,
        'name' => $name,
        'price' => 90000,
        'cost_price' => 70000,
        'stock_quantity' => $stock,
        'status' => 'published',
    ]);
}

/** One stock movement through the real action, at a given moment (UTC). */
function p2Move(array $ctx, Product $product, float $qty, string $type, string $atUtc, array $over = []): void
{
    app(AdjustStockAction::class)->execute(
        productId: $product->id,
        quantityChanged: $qty,
        transactionType: $type,
        userId: $ctx['owner']->id,
        reference: $over['reference'] ?? null,
        description: $over['description'] ?? null,
        reasonCode: $over['reason_code'] ?? null,
        store: $over['store'] ?? $ctx['store'],
        allowNegative: true,
        occurredAt: Carbon::parse($atUtc, 'UTC'),
    );
}

function p2Build(array $ctx, string $month = '2026-11', ?Store $store = null): array
{
    return app(MonthlyStatementBuilder::class)->build($store ?? $ctx['store'], StatementPeriod::month($month));
}

function p2Row(array $statement, Product $product): ?array
{
    return collect($statement['stock']['rows'])->firstWhere('product_id', $product->id);
}

// ── Period ──────────────────────────────────────────────────────────────────

test('November is 1 Nov 00:00 to 30 Nov 23:59:59 in Lagos', function () {
    $period = StatementPeriod::month('2026-11');

    expect($period->from->toDateTimeString())->toBe('2026-10-31 23:00:00')
        ->and($period->to->format('Y-m-d H:i:s'))->toBe('2026-11-30 22:59:59')
        ->and($period->days())->toHaveCount(30)
        ->and($period->label())->toBe('November 2026');
});

// ── B. Stock ────────────────────────────────────────────────────────────────

test('opening plus the movements equals closing, against a hand-built ledger', function () {
    $ctx = p2Shop();
    $phone = p2Product($ctx);

    p2Move($ctx, $phone, 10, 'restock', '2026-10-20 10:00');   // before November
    p2Move($ctx, $phone, -3, 'pos_sale', '2026-11-05 10:00');
    p2Move($ctx, $phone, 5, 'restock', '2026-11-10 10:00');
    p2Move($ctx, $phone, 1, 'pos_void', '2026-11-12 10:00');
    p2Move($ctx, $phone, -1, 'stock_adjustment', '2026-11-15 10:00');
    p2Move($ctx, $phone, -2, 'pos_sale', '2026-12-02 10:00');  // after November

    $row = p2Row(p2Build($ctx), $phone);

    expect($row['opening'])->toBe(10)
        ->and($row['received'])->toBe(5)
        ->and($row['sold'])->toBe(-3)
        ->and($row['returned'])->toBe(1)
        ->and($row['adjusted_manual'])->toBe(-1)
        ->and($row['closing'])->toBe(12)
        ->and($row['closing_value'])->toBe(12 * 70000.0)
        // Stock today is closing minus December's sale.
        ->and((float) ProductStoreStock::where('product_id', $phone->id)->value('quantity'))->toBe(10.0);
});

test('a movement at 00:30 Lagos on 1 November is November, not October', function () {
    $ctx = p2Shop();
    $phone = p2Product($ctx);

    p2Move($ctx, $phone, 4, 'restock', '2026-10-31 23:30');  // 00:30 on 1 Nov in Lagos

    $row = p2Row(p2Build($ctx), $phone);

    expect($row['opening'])->toBe(0)->and($row['received'])->toBe(4)->and($row['closing'])->toBe(4);
});

test('reservations never move the figures, and transfers split by direction', function () {
    $ctx = p2Shop();
    $phone = p2Product($ctx);

    p2Move($ctx, $phone, 6, 'restock', '2026-11-02 10:00');
    p2Move($ctx, $phone, -2, 'store_transfer', '2026-11-03 10:00');
    p2Move($ctx, $phone, 1, 'store_transfer', '2026-11-04 10:00');
    // As ReserveStockAction writes it: a ledger row, shelf quantity untouched.
    \App\Models\InventoryLedger::create([
        'vendor_id' => $ctx['vendor']->id, 'store_id' => $ctx['store']->id, 'product_id' => $phone->id,
        'transaction_type' => 'reserved', 'quantity_change' => 3,
        'occurred_at' => Carbon::parse('2026-11-05 10:00', 'UTC'),
    ]);

    $row = p2Row(p2Build($ctx), $phone);

    expect($row['transfer_out'])->toBe(-2)
        ->and($row['transfer_in'])->toBe(1)
        ->and($row['closing'])->toBe(5);
});

// ── C. Sales per day ────────────────────────────────────────────────────────

test('sales are filed under Lagos days, every day is listed, and tenders split', function () {
    $ctx = p2Shop();
    $at = fn (string $utc) => ['completed_at' => Carbon::parse($utc, 'UTC')];

    // 23:30 UTC on 31 Oct is 00:30 on 1 Nov in Lagos.
    cashSale($ctx['vendor'], $ctx['store'], $ctx['cashier']->id, ['total' => 1000] + $at('2026-10-31 23:30'));
    cashSale($ctx['vendor'], $ctx['store'], $ctx['cashier']->id, ['total' => 2000, 'payment_method' => 'card', 'amount_tendered' => 0] + $at('2026-11-02 10:00'));
    cashSale($ctx['vendor'], $ctx['store'], $ctx['cashier']->id, ['total' => 3000, 'payment_method' => 'bank_transfer', 'amount_tendered' => 0] + $at('2026-11-02 11:00'));
    $debt = cashSale($ctx['vendor'], $ctx['store'], $ctx['cashier']->id, ['total' => 4000, 'payment_method' => 'debt', 'amount_tendered' => 0] + $at('2026-11-02 12:00'));
    PosSalePayment::create(['pos_sale_id' => $debt->id, 'method' => 'debt', 'amount' => 4000]);

    // Split: 2,000 cash + 2,000 cash + 1,000 card on a 4,500 sale, 500 change.
    $split = cashSale($ctx['vendor'], $ctx['store'], $ctx['cashier']->id, ['total' => 4500, 'payment_method' => 'split', 'amount_tendered' => 5000, 'change_given' => 500] + $at('2026-11-02 13:00'));
    PosSalePayment::create(['pos_sale_id' => $split->id, 'method' => 'cash', 'amount' => 2000]);
    PosSalePayment::create(['pos_sale_id' => $split->id, 'method' => 'cash', 'amount' => 2000]);
    PosSalePayment::create(['pos_sale_id' => $split->id, 'method' => 'card', 'amount' => 1000]);

    // 00:30 on 1 Dec in Lagos: not November.
    cashSale($ctx['vendor'], $ctx['store'], $ctx['cashier']->id, ['total' => 9999] + $at('2026-11-30 23:30'));

    $days = collect(p2Build($ctx)['sales_days']['days'])->keyBy('date');

    expect($days)->toHaveCount(30)
        ->and($days['2026-11-01']['sales'])->toBe(1)
        ->and($days['2026-11-01']['cash'])->toBe(1000.0)
        ->and($days['2026-11-02']['sales'])->toBe(4)
        ->and($days['2026-11-02']['cash'])->toBe(3500.0)
        ->and($days['2026-11-02']['card'])->toBe(3000.0)
        ->and($days['2026-11-02']['bank_transfer'])->toBe(3000.0)
        ->and($days['2026-11-02']['debt'])->toBe(4000.0)
        // A quiet Sunday is a zero row, not a missing one.
        ->and($days['2026-11-08']['sales'])->toBe(0)
        ->and($days['2026-11-30']['sales'])->toBe(0);
});

// ── D. Cash per day ─────────────────────────────────────────────────────────

test('the days of cash add up to the summary, and the balance carries in from before', function () {
    $ctx = p2Shop();

    cashSale($ctx['vendor'], $ctx['store'], $ctx['cashier']->id, ['total' => 7000, 'completed_at' => Carbon::parse('2026-10-15 10:00')]);
    cashSale($ctx['vendor'], $ctx['store'], $ctx['cashier']->id, ['total' => 5000, 'completed_at' => Carbon::parse('2026-11-03 10:00')]);
    cashSale($ctx['vendor'], $ctx['store'], $ctx['cashier']->id, ['total' => 6000, 'completed_at' => Carbon::parse('2026-11-20 10:00')]);

    $s = p2Build($ctx);

    expect($s['cash_days']['brought_forward'])->toBe(7000.0)
        ->and($s['cash_days']['totals']['expected'])->toBe($s['summary']['cash']['expected'])
        ->and($s['summary']['cash']['expected'])->toBe(11000.0)
        ->and($s['cash_days']['carried_forward'])->toBe(18000.0);
});

// ── E. Debtors ──────────────────────────────────────────────────────────────

test('debtors are aged by their oldest unpaid credit, payments clearing the oldest first', function () {
    $ctx = p2Shop();
    $customer = PosCustomer::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Ada Obi', 'phone' => '08031234567']);
    $entry = fn (string $direction, float $amount, string $on) => PosCustomerLedgerEntry::create([
        'pos_customer_id' => $customer->id, 'vendor_id' => $ctx['vendor']->id, 'direction' => $direction,
        'amount' => $amount, 'store_id' => $ctx['store']->id, 'occurred_at' => $on, 'description' => 'fixture',
    ]);

    $entry('charge', 3000, '2026-08-15');   // 107 days old at 30 Nov
    $entry('charge', 2000, '2026-10-20');   // 41 days
    $entry('charge', 1000, '2026-11-25');   // 5 days
    $entry('payment', -2500, '2026-11-28'); // clears 2,500 of the August charge

    $debtors = p2Build($ctx)['debtors'];

    expect($debtors['buckets'])->toBe(['0_30' => 1000.0, '31_60' => 2000.0, '61_90' => 0.0, 'over_90' => 500.0])
        ->and($debtors['total_outstanding'])->toBe(3500.0)
        ->and($debtors['debtors'][0])->toMatchArray([
            'name' => 'Ada Obi',
            'outstanding' => 3500.0,
            'oldest_unpaid_at' => '2026-08-15',
            'days_oldest' => 107,
            'bucket' => 'over_90',
            'last_payment_at' => '2026-11-28',
        ])
        ->and($debtors['movement']['new_credit'])->toBe(1000.0)
        ->and($debtors['movement']['repaid'])->toBe(2500.0);
});

test('a debt with no customer named yet is still owed, and a customer deleted since keeps their name', function () {
    $ctx = p2Shop();
    $customer = PosCustomer::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Ada Obi', 'phone' => '08031234567']);
    PosCustomerLedgerEntry::create([
        'pos_customer_id' => $customer->id, 'vendor_id' => $ctx['vendor']->id, 'direction' => 'charge',
        'amount' => 3000, 'store_id' => $ctx['store']->id, 'occurred_at' => '2026-11-25', 'description' => 'fixture',
    ]);
    $customer->delete();

    $unnamed = function (float $amount, string $at, array $over = []) use ($ctx) {
        $sale = cashSale($ctx['vendor'], $ctx['store'], $ctx['cashier']->id, [
            'total' => $amount, 'payment_method' => 'debt', 'amount_tendered' => 0, 'completed_at' => Carbon::parse($at),
        ] + $over);
        DebtToReview::create(['vendor_id' => $ctx['vendor']->id, 'store_id' => $ctx['store']->id, 'pos_sale_id' => $sale->id, 'amount' => $amount]);

        return $sale;
    };
    $old = $unnamed(4000, '2026-10-10 10:00');   // 51 days old at 30 Nov
    $unnamed(500, '2026-11-20 10:00');
    $unnamed(9999, '2026-12-02 10:00');          // after the period
    $unnamed(8888, '2026-11-21 10:00', ['status' => 'voided']);

    $debtors = p2Build($ctx)['debtors'];

    expect($debtors['total_outstanding'])->toBe(7500.0)
        ->and($debtors['buckets'])->toBe(['0_30' => 3500.0, '31_60' => 4000.0, '61_90' => 0.0, 'over_90' => 0.0])
        ->and(array_column($debtors['debtors'], 'outstanding'))->toBe([4000.0, 3000.0, 500.0])
        ->and($debtors['debtors'][0]['name'])->toBe("No customer named ({$old->reference})")
        ->and($debtors['debtors'][1]['name'])->toBe('Ada Obi')
        ->and($debtors['movement']['new_credit'])->toBe(3500.0);
});

// ── H. Data health ──────────────────────────────────────────────────────────

test('every health check is clear on clean records', function () {
    $ctx = p2Shop();
    $phone = p2Product($ctx);
    p2Move($ctx, $phone, 5, 'restock', '2026-11-02 10:00');

    $health = collect(p2Build($ctx)['health'])->keyBy('key');

    expect($health)->toHaveCount(10)
        ->and($health->every(fn ($check) => $check['count'] === 0 && $check['severity'] === 'ok'))->toBeTrue();
});

test('each health check fires on its own bad case', function () {
    $ctx = p2Shop();
    $checks = app(StatementHealthChecks::class);
    $period = StatementPeriod::month('2026-11');

    // Stock entered with no movement record.
    p2Product($ctx, 'Entered By Hand', stock: 5);

    // Sold before any stock was recorded: opens November below zero.
    $early = p2Product($ctx, 'Sold Early');
    p2Move($ctx, $early, -2, 'pos_sale', '2026-10-25 10:00');
    p2Move($ctx, $early, 5, 'restock', '2026-11-03 10:00');

    // Stock changed in November with no movement: written straight to the row.
    $edited = p2Product($ctx, 'Edited Directly');
    Carbon::setTestNow('2026-11-10 10:00:00');
    ProductStoreStock::where('product_id', $edited->id)->first()->update(['quantity' => 9]);
    Carbon::setTestNow();

    // A sale that took no stock off the shelf, with no cost saved on its line.
    $sale = cashSale($ctx['vendor'], $ctx['store'], $ctx['cashier']->id, ['total' => 90000, 'completed_at' => Carbon::parse('2026-11-11 10:00')]);
    PosSaleItem::create(['pos_sale_id' => $sale->id, 'product_id' => $edited->id, 'product_name' => 'Edited Directly', 'unit_price' => 90000, 'quantity' => 1, 'total' => 90000]);

    // A sale with no branch.
    cashSale($ctx['vendor'], $ctx['store'], $ctx['cashier']->id, ['store_id' => null, 'completed_at' => Carbon::parse('2026-11-12 10:00')]);

    // A till still holding sales, and a refused offline sale never got in.
    PosTillSyncState::create(['vendor_id' => $ctx['vendor']->id, 'store_id' => $ctx['store']->id, 'device_id' => 'till-1', 'pending_sales' => 2, 'reported_at' => now()]);
    PosSyncRejection::create(['vendor_id' => $ctx['vendor']->id, 'store_id' => $ctx['store']->id, 'offline_id' => 'x', 'status' => 'rejected', 'payload' => [], 'first_seen_at' => now(), 'last_seen_at' => now()]);

    $cashDays = app(\App\Services\Statements\StatementCashDays::class)->for($ctx['store'], $period);
    $stock = app(\App\Services\Statements\StatementStock::class)->for($ctx['store'], $period);

    expect($checks->unexplainedStock($ctx['store'])['count'])->toBeGreaterThan(0)
        ->and($checks->negativeOpeningStock($stock)['count'])->toBe(1)
        ->and($checks->stockChangesWithoutMovement($ctx['store'], $period)['count'])->toBe(1)
        ->and($checks->salesWithoutStockMovement($ctx['store'], $period)['count'])->toBe(1)
        ->and($checks->salesWithNoStore($ctx['store'], $period)['count'])->toBe(1)
        ->and($checks->tillsHoldingUnsyncedSales($ctx['store'])['count'])->toBe(2)
        ->and($checks->refusedOfflineSales($ctx['store'])['count'])->toBe(1)
        ->and($checks->estimatedCostLines($ctx['store'], $period)['count'])->toBe(1)
        ->and($checks->cashDaysWithoutHandover($cashDays)['count'])->toBe(1)
        ->and($checks->negativeOpeningStock($stock)['severity'])->toBe('problem');

    // Sold below zero inside the period: ends it below zero.
    $short = p2Product($ctx, 'Sold Short');
    p2Move($ctx, $short, 1, 'restock', '2026-11-04 10:00');
    p2Move($ctx, $short, -3, 'pos_sale', '2026-11-05 10:00');
    $stock = app(\App\Services\Statements\StatementStock::class)->for($ctx['store'], $period);

    expect($checks->negativeClosingStock($stock)['count'])->toBeGreaterThanOrEqual(1)
        ->and($stock['totals']['closing_on_shelf'])->toBeGreaterThanOrEqual(0);
});

// ── Archived products ───────────────────────────────────────────────────────

/** A shop sale of $qty units of $product, its line and its stock movement. */
function p2SellLine(array $ctx, Product $product, int $qty, float $unitPrice, string $atUtc): PosSale
{
    $total = $qty * $unitPrice;
    $cost = $qty * (float) $product->cost_price;

    $sale = cashSale($ctx['vendor'], $ctx['store'], $ctx['cashier']->id, ['total' => $total, 'completed_at' => Carbon::parse($atUtc, 'UTC')]);
    PosSaleItem::create([
        'pos_sale_id' => $sale->id, 'product_id' => $product->id, 'product_name' => $product->name,
        'unit_price' => $unitPrice, 'quantity' => $qty, 'total' => $total, 'net_total' => $total,
        'line_cost' => $cost, 'line_profit' => $total - $cost, 'cost_source' => 'snapshot',
    ]);
    p2Move($ctx, $product, -$qty, 'pos_sale', $atUtc);

    return $sale;
}

test('a product archived mid-month stays in that month and the next, with its sales and cost', function () {
    $ctx = p2Shop();
    $phone = p2Product($ctx, 'Itel S25');

    p2Move($ctx, $phone, 10, 'restock', '2026-10-20 10:00');
    p2SellLine($ctx, $phone, 2, 90000, '2026-11-05 10:00');

    // Archived on 15 November, stock left on the shelf.
    Carbon::setTestNow('2026-11-15 10:00:00');
    $result = app(\App\Services\Products\ProductRemoval::class)->remove(collect([$phone->fresh()]));
    Carbon::setTestNow();
    expect($result['archived'])->toBe(1)->and($phone->fresh()->status)->toBe('archived');

    // A till that was offline still had it, and sells one below cost after the archive.
    p2SellLine($ctx, $phone->fresh(), 1, 60000, '2026-11-20 10:00');

    $november = p2Build($ctx);
    $row = p2Row($november, $phone);

    expect($row)->not->toBeNull()
        ->and($row['opening'])->toBe(10)
        ->and($row['sold'])->toBe(-3)
        ->and($row['closing'])->toBe(7)
        ->and($row['closing_value'])->toBe(7 * 70000.0)
        ->and($november['summary']['stock']['closing_units'])->toBe(7)
        // Both sales count towards revenue and cost of goods, before and after the archive.
        ->and($november['summary']['profit']['revenue'])->toBe(240000.0)
        ->and($november['summary']['profit']['cogs'])->toBe(210000.0)
        ->and($november['summary']['profit']['gross_profit'])->toBe(30000.0)
        ->and($november['summary']['sales']['shop_sales'])->toBe(2)
        ->and($november['red_flags']['below_cost']['count'])->toBe(1)
        ->and($november['red_flags']['below_cost']['items'][0]['product'])->toBe('Itel S25');

    // December: no movement, but the seven units are still there.
    $december = p2Row(p2Build($ctx, '2026-12'), $phone);

    expect($december['opening'])->toBe(7)->and($december['closing'])->toBe(7);
});

test('archiving with the stock written off shows the write-off and closes at zero', function () {
    $ctx = p2Shop();
    $phone = p2Product($ctx, 'Itel P55');

    p2Move($ctx, $phone, 6, 'restock', '2026-10-20 10:00');
    p2SellLine($ctx, $phone, 1, 90000, '2026-11-05 10:00');

    Carbon::setTestNow('2026-11-15 10:00:00');
    app(\App\Services\Products\ProductRemoval::class)->remove(collect([$phone->fresh()]), writeOffStock: true, userId: $ctx['owner']->id);
    Carbon::setTestNow();

    $statement = p2Build($ctx);
    $row = p2Row($statement, $phone);
    $flag = $statement['red_flags']['manual_adjustments'];

    expect($row['opening'])->toBe(6)
        ->and($row['sold'])->toBe(-1)
        ->and($row['adjusted_manual'])->toBe(-5)
        ->and($row['closing'])->toBe(0)
        ->and($statement['summary']['profit']['cogs'])->toBe(70000.0)
        // The write-off is the owner's decision, listed with its reason.
        ->and($flag['count'])->toBe(1)
        ->and($flag['items'][0]['reason'])->toBe('archived_write_off')
        ->and($flag['items'][0]['reference'])->toBe('Product archived')
        ->and($flag['items'][0]['product'])->toBe('Itel P55');

    // Nothing left and nothing moved in December: not listed.
    expect(p2Row(p2Build($ctx, '2026-12'), $phone))->toBeNull();
});

// ── G. Red flags ────────────────────────────────────────────────────────────

test('hand adjustments and the old count corrections are flagged, the automatic ones as approved by nobody', function () {
    $ctx = p2Shop();
    $phone = p2Product($ctx);
    p2Move($ctx, $phone, 10, 'restock', '2026-11-01 10:00');
    p2Move($ctx, $phone, -1, 'stock_adjustment', '2026-11-04 10:00', ['description' => 'Broken screen']);
    p2Move($ctx, $phone, -2, 'audit_correction', '2026-11-05 10:00', ['reference' => 'Inventory Count #7']);

    $flags = p2Build($ctx)['red_flags'];

    expect($flags['manual_adjustments']['count'])->toBe(1)
        ->and($flags['legacy_count_adjustments']['count'])->toBe(1)
        ->and($flags['legacy_count_adjustments']['approved_by_nobody'])->toBe(1);
});

test('a picker part-payment that has not completed a unit is flagged with who took it', function () {
    $ctx = p2Shop();
    $phone = p2Product($ctx);
    p2Move($ctx, $phone, 5, 'restock', '2026-11-01 10:00');
    $picker = \App\Models\Picker::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Musa']);

    Carbon::setTestNow('2026-11-06 10:00:00');
    $picking = app(\App\Actions\Pickings\ReleaseToPickerAction::class)->execute($picker, $ctx['store'], [['product_id' => $phone->id, 'quantity' => 1]]);
    app(\App\Actions\Pickings\RecordPickingPaymentAction::class)->execute($picker, $ctx['store'], 40000, [$picking->items->first()->id], userId: $ctx['cashier']->id, paymentMethod: 'cash');
    Carbon::setTestNow();

    $flag = p2Build($ctx)['red_flags']['unfinished_picker_payments'];

    expect($flag['count'])->toBe(1)
        ->and($flag['total'])->toBe(40000.0)
        ->and($flag['items'][0]['collected_by'])->toBe(['Ngozi'])
        ->and($flag['items'][0]['methods'])->toBe(['cash']);
});

test('the draft is plain data that survives a JSON round trip unchanged', function () {
    $ctx = p2Shop();
    $phone = p2Product($ctx);
    p2Move($ctx, $phone, 3, 'restock', '2026-11-02 10:00');

    $s = p2Build($ctx);

    expect(json_decode(json_encode($s), true))->toEqual($s);
});
