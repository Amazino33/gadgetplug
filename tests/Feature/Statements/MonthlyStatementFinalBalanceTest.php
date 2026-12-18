<?php

// Phase 4: the Final balance at the top of the statement — goods at cost
// (responsible for, accounted for, missing), money (cash short), the total to
// explain, and profit after missing goods. Approved counts only; never a 0
// for goods nobody counted.

use App\Actions\Inventory\AdjustStockAction;
use App\Models\AuditSession;
use App\Models\Category;
use App\Models\Picker;
use App\Models\Picking;
use App\Models\PickingItem;
use App\Models\PickingLedgerEntry;
use App\Models\PosSaleItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Statements\MonthlyStatementBuilder;
use App\Services\Statements\StatementPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

require_once __DIR__.'/../Cash/Helpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-12-10 10:00:00'));
afterEach(fn () => Carbon::setTestNow());

function fbShop(): array
{
    $owner = User::factory()->create();
    $vendor = Vendor::create(['user_id' => $owner->id, 'name' => 'Balance Shop '.uniqid()]);
    $counter = User::factory()->create(['name' => 'Counter']);

    return ['owner' => $owner, 'vendor' => $vendor, 'store' => $vendor->defaultStore, 'counter' => $counter];
}

/** A phone costing ₦70,000. */
function fbProduct(array $ctx, string $name = 'Itel A70'): Product
{
    return Product::create([
        'vendor_id' => $ctx['vendor']->id,
        'store_id' => $ctx['store']->id,
        'category_id' => Category::create(['name' => 'Phones '.uniqid()])->id,
        'name' => $name,
        'price' => 90000,
        'cost_price' => 70000,
        'stock_quantity' => 0,
        'status' => 'published',
    ]);
}

function fbMove(array $ctx, Product $product, float $qty, string $type, string $atUtc): void
{
    app(AdjustStockAction::class)->execute(
        productId: $product->id,
        quantityChanged: $qty,
        transactionType: $type,
        userId: $ctx['owner']->id,
        store: $ctx['store'],
        allowNegative: true,
        occurredAt: Carbon::parse($atUtc, 'UTC'),
    );
}

/**
 * A sale of $qty units with $savedUnitCost saved on its line (the cost when it
 * sold), and its stock movement unless it is a picker's sale (PICK-…), whose
 * goods left the shelf when the picker took them.
 */
function fbSell(array $ctx, Product $product, int $qty, float $savedUnitCost, string $atUtc, bool $movesStock = true): void
{
    $total = $qty * 90000;
    $sale = cashSale($ctx['vendor'], $ctx['store'], $ctx['owner']->id, ['total' => $total, 'completed_at' => Carbon::parse($atUtc, 'UTC')]);
    PosSaleItem::create([
        'pos_sale_id' => $sale->id, 'product_id' => $product->id, 'product_name' => $product->name,
        'unit_price' => 90000, 'quantity' => $qty, 'total' => $total, 'net_total' => $total,
        'line_cost' => $qty * $savedUnitCost, 'line_profit' => $total - $qty * $savedUnitCost, 'cost_source' => 'snapshot',
    ]);

    if ($movesStock) {
        fbMove($ctx, $product, -$qty, 'pos_sale', $atUtc);
    }
}

/** A count two people agreed on, final at $atUtc, as ProcessAuditCountAction leaves it. */
function fbCount(array $ctx, Product $product, float $system, float $counted, string $atUtc, string $status = 'verified'): AuditSession
{
    Carbon::setTestNow($atUtc);

    $line = AuditSession::create([
        'vendor_id' => $ctx['vendor']->id,
        'product_id' => $product->id,
        'system_quantity' => $system,
        'storekeeper_a_id' => $ctx['counter']->id,
        'count_a' => $counted,
        'storekeeper_b_id' => $ctx['owner']->id,
        'count_b' => $counted,
        'status' => $status,
    ]);

    if ($status === 'verified' && $counted != $system) {
        fbMove($ctx, $product, $counted - $system, 'audit_correction', $atUtc);
    }

    Carbon::setTestNow('2026-12-10 10:00:00');

    return $line;
}

function fbGoods(array $ctx, string $month = '2026-11'): array
{
    return app(MonthlyStatementBuilder::class)->build($ctx['store'], StatementPeriod::month($month))['final_balance'];
}

test('goods add up exactly: sold is the cost of goods in profit, cost price changes are their own line, the rest is what the count found', function () {
    $ctx = fbShop();
    $phone = fbProduct($ctx); // ₦70,000 today

    fbMove($ctx, $phone, 10, 'restock', '2026-10-15 10:00');          // opening 10
    fbMove($ctx, $phone, 5, 'restock', '2026-11-02 10:00');           // received 5
    fbSell($ctx, $phone, 8, 65000, '2026-11-05 10:00');               // sold 8, ₦65,000 each when sold
    fbMove($ctx, $phone, -1, 'stock_adjustment', '2026-11-08 10:00'); // written off by hand

    // 2 out with a picker; 1 paid for (a PICK- sale at ₦70,000), 1 still out at the end.
    fbMove($ctx, $phone, -2, 'picking_out', '2026-11-07 10:00');
    $picker = Picker::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Musa']);
    $picking = Picking::create(['vendor_id' => $ctx['vendor']->id, 'store_id' => $ctx['store']->id, 'picker_id' => $picker->id, 'taken_at' => Carbon::parse('2026-11-07 10:00')]);
    $item = PickingItem::create(['picking_id' => $picking->id, 'product_id' => $phone->id, 'quantity' => 2, 'unit_cost' => 70000]);
    PickingLedgerEntry::create(['vendor_id' => $ctx['vendor']->id, 'picking_item_id' => $item->id, 'direction' => 'payment', 'quantity' => 1, 'amount' => 90000, 'created_at' => Carbon::parse('2026-11-10 10:00')]);
    fbSell($ctx, $phone, 1, 70000, '2026-11-10 10:00', movesStock: false);

    // Books say 4 on the shelf; the approved count finds 2.
    fbCount($ctx, $phone, 4, 2, '2026-11-20 12:00');

    $s = app(MonthlyStatementBuilder::class)->build($ctx['store'], StatementPeriod::month('2026-11'));
    $goods = $s['final_balance']['goods'];

    expect($goods['responsible'])->toMatchArray([
        'opening_shelf' => 700000.0, 'opening_with_pickers' => 0.0, 'received' => 350000.0, 'total' => 1050000.0,
    ])
        ->and($goods['accounted'])->toMatchArray([
            'sold' => 590000.0,               // 8 × 65,000 + 1 × 70,000
            'cost_price_changes' => 40000.0,  // 8 × (70,000 − 65,000)
            'sold_no_cost' => 0.0,
            'written_off' => 70000.0, 'with_pickers_end' => 70000.0, 'on_shelf_end' => 140000.0,
            'total' => 910000.0,
        ])
        ->and($goods['accounted']['sold'])->toBe((float) $s['summary']['profit']['cogs'])
        ->and($goods['missing'])->toBe(140000.0)
        ->and($goods['found_by_counts'])->toBe(140000.0)
        ->and($goods['records_gap'])->toBe(0.0)
        ->and($goods['coverage'])->toBe('counted')
        ->and($goods['counts'])->toMatchArray(['products_counted' => 1, 'first_day' => '2026-11-20']);

    $html = view('statements.monthly-pdf', ['s' => $s, 'doc' => ['status' => 'draft']])->render();
    expect($html)->toContain('Cost price changes during the month</td><td class="num">₦40,000.00');
});

test('a sale line with no cost saved is valued at today\'s cost on its own line, not hidden in cost price changes', function () {
    $ctx = fbShop();
    $phone = fbProduct($ctx);
    fbMove($ctx, $phone, 3, 'restock', '2026-10-15 10:00');

    $sale = cashSale($ctx['vendor'], $ctx['store'], $ctx['owner']->id, ['total' => 90000, 'completed_at' => Carbon::parse('2026-11-05 10:00', 'UTC')]);
    PosSaleItem::create([
        'pos_sale_id' => $sale->id, 'product_id' => $phone->id, 'product_name' => $phone->name,
        'unit_price' => 90000, 'quantity' => 1, 'total' => 90000, 'net_total' => 90000, 'line_cost' => null,
    ]);
    fbMove($ctx, $phone, -1, 'pos_sale', '2026-11-05 10:00');
    fbCount($ctx, $phone, 2, 2, '2026-11-20 12:00');

    $goods = fbGoods($ctx)['goods'];

    expect($goods['accounted'])->toMatchArray(['sold' => 0.0, 'sold_no_cost' => 70000.0, 'cost_price_changes' => 0.0])
        ->and($goods['missing'])->toBe(0.0)
        ->and($goods['records_gap'])->toBe(0.0);
});

test('the total to explain is cash short plus missing goods, and profit comes down by the missing goods', function () {
    $ctx = fbShop();
    $phone = fbProduct($ctx);
    fbMove($ctx, $phone, 4, 'restock', '2026-10-15 10:00');
    fbCount($ctx, $phone, 4, 3, '2026-11-20 12:00');

    $fb = fbGoods($ctx);

    expect($fb['goods']['missing'])->toBe(70000.0)
        ->and($fb['money']['short'])->toBe(round($fb['money']['expected'] - $fb['money']['confirmed'], 2))
        ->and($fb['total_to_explain'])->toBe(round($fb['money']['short'] + 70000, 2))
        ->and($fb['profit']['after_missing'])->toBe(round($fb['profit']['gross_profit'] - $fb['profit']['expenses'] - 70000, 2));
});

test('with no approved count, missing goods are unknown — never 0 — and the statement stays provisional', function () {
    $ctx = fbShop();
    $phone = fbProduct($ctx);
    fbMove($ctx, $phone, 6, 'restock', '2026-11-02 10:00');

    $s = app(MonthlyStatementBuilder::class)->build($ctx['store'], StatementPeriod::month('2026-11'));
    $fb = $s['final_balance'];

    expect($fb['goods']['coverage'])->toBe('not_counted')
        ->and($fb['goods']['missing'])->toBeNull()
        ->and($fb['total_to_explain'])->toBeNull()
        ->and($fb['profit']['after_missing'])->toBeNull()
        ->and(collect($s['provisional']['reasons'])->pluck('key'))->toContain('goods_not_counted');

    $html = view('statements.monthly-pdf', ['s' => $s, 'doc' => ['status' => 'draft']])->render();

    expect($html)->toContain('Not counted yet: missing goods unknown')
        ->toContain('<td>Missing goods</td><td class="num">unknown</td>')
        ->toContain('+ goods unknown');
});

test('a count still waiting for a decision is not a count', function () {
    $ctx = fbShop();
    $phone = fbProduct($ctx);
    fbMove($ctx, $phone, 6, 'restock', '2026-11-02 10:00');
    fbCount($ctx, $phone, 6, 4, '2026-11-20 12:00', status: 'discrepancy');

    expect(fbGoods($ctx)['goods'])->toMatchArray(['coverage' => 'not_counted', 'missing' => null]);
});

test('products holding stock that nobody counted are listed apart, and keep it provisional', function () {
    $ctx = fbShop();
    $counted = fbProduct($ctx, 'Counted');
    $other = fbProduct($ctx, 'Not counted');
    fbMove($ctx, $counted, 3, 'restock', '2026-10-15 10:00');
    fbMove($ctx, $other, 2, 'restock', '2026-10-15 10:00');
    fbCount($ctx, $counted, 3, 3, '2026-11-20 12:00');

    $s = app(MonthlyStatementBuilder::class)->build($ctx['store'], StatementPeriod::month('2026-11'));
    $goods = $s['final_balance']['goods'];

    expect($goods['coverage'])->toBe('partial')
        ->and($goods['missing'])->toBe(0.0)
        ->and($goods['not_counted'])->toBe(['products' => 1, 'value' => 140000.0])
        ->and(collect($s['provisional']['reasons'])->firstWhere('key', 'goods_not_counted')['label'])
        ->toContain('1 product(s) holding stock were not counted');
});

test('when the only count came after the month ended, the goods run to that day and say so', function () {
    $ctx = fbShop();
    $phone = fbProduct($ctx);
    fbMove($ctx, $phone, 5, 'restock', '2026-10-15 10:00');
    fbSell($ctx, $phone, 1, 70000, '2026-12-02 10:00');
    fbCount($ctx, $phone, 4, 3, '2026-12-03 12:00');

    $goods = fbGoods($ctx)['goods'];

    expect($goods['window'])->toBe(['from_date' => '2026-11-01', 'to_date' => '2026-12-03', 'extended' => true])
        ->and($goods['accounted']['sold'])->toBe(70000.0)
        ->and($goods['missing'])->toBe(70000.0)
        ->and($goods['coverage'])->toBe('counted');
});

test('a branch holding nothing has nothing to count and is not held provisional for it', function () {
    $ctx = fbShop();

    $s = app(MonthlyStatementBuilder::class)->build($ctx['store'], StatementPeriod::month('2026-11'));

    expect($s['final_balance']['goods']['coverage'])->toBe('no_stock')
        ->and(collect($s['provisional']['reasons'])->pluck('key'))->not->toContain('goods_not_counted');
});

test('customer debt is shown apart, as owed, not as missing', function () {
    $ctx = fbShop();
    $s = app(MonthlyStatementBuilder::class)->build($ctx['store'], StatementPeriod::month('2026-11'));

    expect($s['final_balance']['owed_by_customers'])->toBe((float) $s['summary']['debt']['outstanding']);

    $html = view('statements.monthly-pdf', ['s' => $s, 'doc' => ['status' => 'draft']])->render();
    expect($html)->toContain('Owed by customers')->toContain('owed, not missing');
});

// ── Record repairs are not counts (pulled forward from Phase 5b) ────────────

function fbLedger(array $ctx, Product $product, float $qty, string $type, string $reference, string $atUtc): void
{
    app(AdjustStockAction::class)->execute(
        productId: $product->id,
        quantityChanged: $qty,
        transactionType: $type,
        userId: $ctx['owner']->id,
        reference: $reference,
        store: $ctx['store'],
        allowNegative: true,
        occurredAt: Carbon::parse($atUtc, 'UTC'),
    );
}

test('record repairs, new type or old, are never found by a count: they get their own line', function () {
    $ctx = fbShop();
    $counted = fbProduct($ctx, 'Counted');
    $repaired = fbProduct($ctx, 'Repaired');
    fbMove($ctx, $counted, 5, 'restock', '2026-10-15 10:00');
    fbMove($ctx, $repaired, 5, 'restock', '2026-10-15 10:00');

    // A real count: 1 missing.
    fbCount($ctx, $counted, 5, 4, '2026-11-14 12:00');
    // Two repairs on another product: an old one written as a count
    // correction, and one under the new type.
    fbLedger($ctx, $repaired, -2, 'audit_correction', 'Reversal — Audit #99', '2026-11-16 10:00');
    fbLedger($ctx, $repaired, -1, 'stock_repair', 'Restore from overwrite — count #7', '2026-11-17 10:00');

    $s = app(MonthlyStatementBuilder::class)->build($ctx['store'], StatementPeriod::month('2026-11'));
    $goods = $s['final_balance']['goods'];

    expect($goods['missing'])->toBe(70000.0)                        // only the count
        ->and($goods['found_by_counts'])->toBe(70000.0)
        ->and($goods['accounted']['record_repairs'])->toBe(210000.0)  // 3 × 70,000 off the records
        ->and($goods['records_gap'])->toBe(0.0)
        ->and($goods['counts']['products_counted'])->toBe(1);        // a repair is no count

    // Red flags: the old count's list no longer holds the repair; repairs have their own.
    expect($s['red_flags']['legacy_count_adjustments']['count'])->toBe(1)
        ->and($s['red_flags']['record_repairs']['count'])->toBe(2);

    $html = view('statements.monthly-pdf', ['s' => $s, 'doc' => ['status' => 'draft']])->render();
    expect($html)->toContain('Record repairs (fixing records, not a count)')
        ->toContain('Anything missing after a product\'s last count is not known until it is counted again.')
        ->toContain('On the shelf at the end (books, after the counts)');
});

test('the screen says when the counts were made', function () {
    $ctx = fbShop();
    $phone = fbProduct($ctx);
    fbMove($ctx, $phone, 4, 'restock', '2026-10-15 10:00');
    fbCount($ctx, $phone, 4, 3, '2026-11-14 12:00');

    $s = app(MonthlyStatementBuilder::class)->build($ctx['store'], StatementPeriod::month('2026-11'));
    $html = view('filament.vendor.statements.monthly-draft', ['s' => $s])->render();

    expect($html)->toContain('counted 14 Nov 2026')
        ->toContain("Anything missing after a product's last count is not known until it is counted again.");
});

test('a statement frozen before record repairs existed still prints', function () {
    $ctx = fbShop();
    $s = app(MonthlyStatementBuilder::class)->build($ctx['store'], StatementPeriod::month('2026-11'));
    unset($s['red_flags']['record_repairs'], $s['final_balance']['goods']['accounted']['record_repairs']);

    expect(view('statements.monthly-pdf', ['s' => $s, 'doc' => ['status' => 'draft']])->render())->toContain('Final balance')
        ->and(view('filament.vendor.statements.monthly-draft', ['s' => $s])->render())->toContain('Final balance');
});
