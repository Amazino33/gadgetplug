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
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Statements\MonthlyStatementBuilder;
use App\Services\Statements\StatementPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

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

test('goods add up exactly: responsible for minus accounted for is what the approved count found missing', function () {
    $ctx = fbShop();
    $phone = fbProduct($ctx);

    fbMove($ctx, $phone, 10, 'restock', '2026-10-15 10:00');     // opening 10
    fbMove($ctx, $phone, 5, 'restock', '2026-11-02 10:00');      // received 5
    fbMove($ctx, $phone, -8, 'pos_sale', '2026-11-05 10:00');    // sold 8
    fbMove($ctx, $phone, 1, 'pos_return', '2026-11-06 10:00');   // a customer brought 1 back
    fbMove($ctx, $phone, -1, 'stock_adjustment', '2026-11-08 10:00'); // written off by hand

    // 2 out with a picker; 1 paid for, 1 still out at the end.
    fbMove($ctx, $phone, -2, 'picking_out', '2026-11-07 10:00');
    $picker = Picker::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Musa']);
    $picking = Picking::create(['vendor_id' => $ctx['vendor']->id, 'store_id' => $ctx['store']->id, 'picker_id' => $picker->id, 'taken_at' => Carbon::parse('2026-11-07 10:00')]);
    $item = PickingItem::create(['picking_id' => $picking->id, 'product_id' => $phone->id, 'quantity' => 2, 'unit_cost' => 70000]);
    PickingLedgerEntry::create(['vendor_id' => $ctx['vendor']->id, 'picking_item_id' => $item->id, 'direction' => 'payment', 'quantity' => 1, 'amount' => 90000, 'created_at' => Carbon::parse('2026-11-10 10:00')]);

    // Books say 5 on the shelf; the approved count finds 3.
    fbCount($ctx, $phone, 5, 3, '2026-11-20 12:00');

    $goods = fbGoods($ctx)['goods'];

    expect($goods['responsible'])->toMatchArray([
        'opening_shelf' => 700000.0, 'opening_with_pickers' => 0.0, 'received' => 350000.0,
        'customer_returns' => 70000.0, 'total' => 1120000.0,
    ])
        ->and($goods['accounted'])->toMatchArray([
            'sold_till' => 560000.0, 'sold_by_pickers' => 70000.0, 'written_off' => 70000.0,
            'with_pickers_end' => 70000.0, 'on_shelf_end' => 210000.0, 'total' => 980000.0,
        ])
        ->and($goods['missing'])->toBe(140000.0)
        ->and($goods['found_by_counts'])->toBe(140000.0)
        ->and($goods['records_gap'])->toBe(0.0)
        ->and($goods['coverage'])->toBe('counted')
        ->and($goods['counts'])->toMatchArray(['products_counted' => 1, 'first_day' => '2026-11-20']);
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
    fbMove($ctx, $phone, -1, 'pos_sale', '2026-12-02 10:00');
    fbCount($ctx, $phone, 4, 3, '2026-12-03 12:00');

    $goods = fbGoods($ctx)['goods'];

    expect($goods['window'])->toBe(['from_date' => '2026-11-01', 'to_date' => '2026-12-03', 'extended' => true])
        ->and($goods['accounted']['sold_till'])->toBe(70000.0)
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
