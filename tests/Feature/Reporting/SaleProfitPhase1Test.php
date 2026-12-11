<?php

use App\Actions\Procurement\ApproveProcurementAction;
use App\Models\Category;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\Procurement;
use App\Models\ProcurementItem;
use App\Models\Product;
use App\Models\ProductStoreStock;
use App\Models\ProductUnit;
use App\Models\StockCostLayer;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Pos\SaleLineCosting;
use App\Services\Products\PriceBelowCost;
use App\Services\Reporting\FinancialReportService;
use App\Services\Reporting\SalesReportService;
use App\Services\VendorRoles;
use Database\Seeders\VendorPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

// Sales & Profit, Phase 1: every sold line saves its money, cost and profit,
// in the unit it was sold in, and every screen reads those same figures. The
// cost is the delivery batches the units came from; unit_cost × quantity is
// only the fallback for a line with no batch cost.
// The numbered tests are the brief's acceptance tests 1–4.

/**
 * A drinks shop: a piece costs ₦750 and sells for ₦900; a crate of 12 sells
 * for ₦10,000 (₦5,000 the half). Halves are on.
 */
function profitShop(array $product = []): array
{
    (new VendorPermissionsSeeder())->run();

    $owner = User::factory()->create();
    $vendor = Vendor::create([
        'user_id'                => $owner->id,
        'name'                   => 'Profit Mart '.uniqid(),
        'pos_min_margin_percent' => 0,
        'allow_half_quantities'  => true,
    ]);
    VendorRoles::seedFor($vendor);

    $product = Product::create(array_merge([
        'vendor_id'                => $vendor->id,
        'store_id'                 => $vendor->defaultStore?->id,
        'category_id'              => Category::create(['name' => 'Drinks '.uniqid()])->id,
        'name'                     => 'Malt Drink',
        'base_unit'                => 'Piece',
        'price'                    => 900,
        'cost_price'               => 750,
        'allow_pos_price_override' => false,
        'stock_quantity'           => 240,
        'status'                   => 'published',
        'show_in_pos'              => true,
    ], $product));

    // One delivery, at the product's cost (none when the product has none).
    StockCostLayer::where('product_id', $product->id)->delete();
    StockCostLayer::create([
        'product_id' => $product->id, 'store_id' => ProductStoreStock::where('product_id', $product->id)->value('store_id'),
        'unit_cost' => SaleLineCosting::knownCost($product->cost_price), 'quantity_received' => 240,
        'quantity_remaining' => 240, 'received_at' => now()->subDay(),
    ]);

    $piece = ProductUnit::where('product_id', $product->id)->where('is_base', true)->first();
    $crate = ProductUnit::create([
        'product_id' => $product->id, 'name' => 'Crate', 'conversion_factor' => 12,
        'price' => 10000, 'half_price' => 5000, 'is_base' => false, 'is_active' => true,
    ]);

    return compact('owner', 'vendor', 'product', 'piece', 'crate');
}

/** Rings one line up at the till through the real endpoint. */
function ringUp(array $ctx, ProductUnit $unit, int|float $qty, float $price, array $sale = []): array
{
    Sanctum::actingAs($ctx['owner']);

    return test()->postJson('/api/pos/sales', array_merge([
        'vendor_id'       => $ctx['vendor']->id,
        'items'           => [[
            'product_id'      => $ctx['product']->id,
            'product_name'    => 'Malt Drink',
            'unit_price'      => $price,
            'quantity'        => $qty,
            'product_unit_id' => $unit->id,
            'unit_qty'        => $qty,
            'price_type'      => 'retail',
        ]],
        'payment_method'  => 'cash',
        'amount_tendered' => 100000,
        'vat_rate'        => 0,
    ], $sale))->assertSuccessful()->json();
}

function todaysSummary(array $ctx): array
{
    return app(SalesReportService::class)->summary($ctx['vendor']->id, now()->subDay(), now()->addDay());
}

function todaysPnl(array $ctx): array
{
    return app(FinancialReportService::class)->report($ctx['vendor']->id, now()->subDay(), now()->addDay());
}

// ═══ Acceptance 1–4 ═══════════════════════════════════════════════════════

it('1. costs a crate of 12 at ₦9,000 and earns ₦1,000 on it', function () {
    $ctx = profitShop();

    ringUp($ctx, $ctx['crate'], 1, 10000);

    $line = PosSaleItem::sole();

    expect((float) $line->quantity)->toEqual(12.0)
        ->and((float) $line->net_total)->toBe(10000.0)
        ->and((float) $line->line_cost)->toBe(9000.0)
        ->and((float) $line->line_profit)->toBe(1000.0)
        ->and($line->cost_source)->toBe('batch');
});

it('1. costs half a crate at ₦4,500 and earns ₦500 on it', function () {
    $ctx = profitShop();

    ringUp($ctx, $ctx['crate'], 0.5, 10000);

    $line = PosSaleItem::sole();

    expect((float) $line->quantity)->toEqual(6.0)
        ->and((float) $line->net_total)->toBe(5000.0)
        ->and((float) $line->line_cost)->toBe(4500.0)
        ->and((float) $line->line_profit)->toBe(500.0);
});

it('2. costs a single piece at ₦750 and earns ₦150 on it', function () {
    $ctx = profitShop();

    ringUp($ctx, $ctx['piece'], 1, 900);

    $line = PosSaleItem::sole();

    expect((float) $line->line_cost)->toBe(750.0)
        ->and((float) $line->line_profit)->toBe(150.0)
        ->and(todaysSummary($ctx)['profit'])->toBe(150.0);
});

it('3. a later purchase at a new cost leaves what an earlier sale earned alone', function () {
    $ctx = profitShop();
    ringUp($ctx, $ctx['crate'], 1, 10000);

    // The next delivery costs ₦800 a piece (₦9,600 a crate).
    $ctx['product']->update(['cost_price' => 800]);

    expect(todaysSummary($ctx)['profit'])->toBe(1000.0)
        ->and(todaysPnl($ctx)['product_cost'])->toBe(9000.0);
});

it('4. a product with no cost shows as no cost, not as 100% profit', function () {
    $ctx = profitShop(['cost_price' => null]);

    ringUp($ctx, $ctx['crate'], 1, 10000);

    $line = PosSaleItem::sole();
    $summary = todaysSummary($ctx);
    $pnl = todaysPnl($ctx);

    expect($line->line_cost)->toBeNull()
        ->and($line->line_profit)->toBeNull()
        ->and($line->cost_source)->toBeNull()
        ->and($summary['profit'])->toBe(0.0)
        ->and($summary['no_cost_revenue'])->toBe(10000.0)
        ->and($summary['no_cost_lines'])->toBe(1)
        ->and($pnl['no_cost_revenue'])->toBe(10000.0)
        ->and($pnl['net_profit'])->toBe(0.0);
});

it('treats a cost of zero as no cost, and saves it as none', function () {
    $ctx = profitShop(['cost_price' => 0]);

    ringUp($ctx, $ctx['piece'], 1, 900);

    $line = PosSaleItem::sole();

    expect($line->unit_cost)->toBeNull()
        ->and($line->line_cost)->toBeNull()
        ->and(todaysSummary($ctx)['no_cost_revenue'])->toBe(900.0);
});

// ═══ Offline sync and whole-cart discounts ══════════════════════════════

it('costs a sale that arrives through offline sync the same way', function () {
    $ctx = profitShop();
    Sanctum::actingAs($ctx['owner']);

    test()->postJson('/api/pos/sync', [
        'vendor_id' => $ctx['vendor']->id,
        'sales'     => [[
            'offline_id'      => 'profit-sync-1',
            'items'           => [[
                'product_id' => $ctx['product']->id, 'product_name' => 'Malt Drink',
                'unit_price' => 10000, 'quantity' => 1, 'total' => 10000,
                'product_unit_id' => $ctx['crate']->id, 'unit_qty' => 1,
            ]],
            'total'           => 10000,
            'vat_amount'      => 0,
            'payment_method'  => 'cash',
            'amount_tendered' => 10000,
            'completed_at'    => now()->subMinutes(10)->toDateTimeString(),
            'store_id'        => $ctx['vendor']->defaultStore?->id,
            'payments'        => null,
        ]],
    ])->assertSuccessful()->assertJsonPath('results.0.status', 'synced');

    $line = PosSaleItem::sole();

    // The batch cost is now written onto a synced line too.
    expect((float) $line->cost_total)->toBe(9000.0)
        ->and((float) $line->line_cost)->toBe(9000.0)
        ->and((float) $line->line_profit)->toBe(1000.0)
        ->and($line->cost_source)->toBe('batch');
});

it('costs a sale at the batches it drew from, not at the latest purchase price', function () {
    $ctx = profitShop();

    // A dearer delivery arrives after the first: ₦800 a piece. The product's
    // cost is now ₦800, but the oldest stock (₦750) goes out first.
    StockCostLayer::create([
        'product_id' => $ctx['product']->id, 'store_id' => ProductStoreStock::where('product_id', $ctx['product']->id)->value('store_id'),
        'unit_cost' => 800, 'quantity_received' => 12, 'quantity_remaining' => 12, 'received_at' => now(),
    ]);
    $ctx['product']->update(['cost_price' => 800]);

    ringUp($ctx, $ctx['crate'], 1, 10000);

    $line = PosSaleItem::sole();

    expect((float) $line->unit_cost)->toBe(800.0)
        ->and((float) $line->line_cost)->toBe(9000.0)
        ->and($line->cost_source)->toBe('batch')
        ->and(todaysPnl($ctx)['product_cost'])->toBe(9000.0)
        ->and(todaysSummary($ctx)['profit'])->toBe(1000.0);
});

it('falls back to unit_cost when the batches it drew from had no cost, and says so', function () {
    $ctx = profitShop();

    // The stock on the shelf arrived with no cost recorded.
    StockCostLayer::where('product_id', $ctx['product']->id)->update(['unit_cost' => null]);

    ringUp($ctx, $ctx['crate'], 1, 10000);

    $line = PosSaleItem::sole();

    // Not ₦0 from the empty batches (which would read as 100% profit).
    expect($line->cost_estimated)->toBeTrue()
        ->and((float) $line->line_cost)->toBe(9000.0)
        ->and($line->cost_source)->toBe('fallback');
});

it('spreads a whole-cart discount across the lines so they add up to the receipt', function () {
    $ctx = profitShop();

    $sale = PosSale::create([
        'reference' => 'POS-CART-'.uniqid(), 'vendor_id' => $ctx['vendor']->id,
        'cashier_id' => $ctx['owner']->id,
        'subtotal' => 10000, 'discount_amount' => 1000, 'vat_amount' => 0, 'total' => 9000,
        'payment_method' => 'cash', 'status' => 'completed', 'completed_at' => now(),
    ]);
    foreach ([[6000, 400], [4000, 300]] as [$total, $cost]) {
        PosSaleItem::create([
            'pos_sale_id' => $sale->id, 'product_id' => $ctx['product']->id, 'product_name' => 'Line',
            'unit_price' => $total / 10, 'unit_cost' => $cost, 'quantity' => 10,
            'discount_amount' => 0, 'total' => $total,
        ]);
    }

    SaleLineCosting::stamp($sale);

    $lines = PosSaleItem::orderBy('id')->get();
    $summary = todaysSummary($ctx);

    expect((float) $lines[0]->net_total)->toBe(5400.0)
        ->and((float) $lines[1]->net_total)->toBe(3600.0)
        ->and((float) $lines[0]->line_profit)->toBe(1400.0)
        ->and((float) $lines[1]->line_profit)->toBe(600.0)
        // Lines add up to the receipt, and profit + cost = sales.
        ->and((float) $lines->sum('net_total'))->toBe(9000.0)
        ->and($summary['revenue'])->toBe(9000.0)
        ->and($summary['profit'] + $summary['cost'])->toBe(9000.0);
});

it('never loses or invents a kobo when a cart discount does not divide evenly', function () {
    $ctx = profitShop();

    $sale = PosSale::create([
        'reference' => 'POS-ODD-'.uniqid(), 'vendor_id' => $ctx['vendor']->id,
        'cashier_id' => $ctx['owner']->id,
        'subtotal' => 100, 'discount_amount' => 10, 'vat_amount' => 0, 'total' => 90,
        'payment_method' => 'cash', 'status' => 'completed', 'completed_at' => now(),
    ]);
    foreach ([33.33, 33.33, 33.34] as $total) {
        PosSaleItem::create([
            'pos_sale_id' => $sale->id, 'product_id' => $ctx['product']->id, 'product_name' => 'Line',
            'unit_price' => $total, 'unit_cost' => 10, 'quantity' => 1, 'discount_amount' => 0, 'total' => $total,
        ]);
    }

    SaleLineCosting::stamp($sale);

    expect(round((float) PosSaleItem::sum('net_total'), 2))->toBe(90.0);
});

// ═══ Refunds take back the cost of the goods ════════════════════════════

it('a full refund takes back the goods\' cost, so the day shows no profit rather than a loss', function () {
    $ctx = profitShop();
    $sale = ringUp($ctx, $ctx['crate'], 1, 10000);

    test()->postJson("/api/pos/sales/{$sale['id']}/return", [
        'items'         => [['product_id' => $ctx['product']->id, 'quantity' => 12]],
        'refund_method' => 'cash',
    ])->assertSuccessful();

    $summary = todaysSummary($ctx);
    $pnl = todaysPnl($ctx);

    // Before: revenue 10,000 − refund 10,000 − cost 9,000 = −9,000.
    expect($summary['revenue'])->toBe(0.0)
        ->and($summary['cost'])->toBe(0.0)
        ->and($summary['profit'])->toBe(0.0)
        ->and($pnl['product_cost'])->toBe(0.0)
        ->and($pnl['net_profit'])->toBe(0.0);
});

it('a refund-and-ring-again correction no longer counts the goods\' cost twice', function () {
    $ctx = profitShop();
    $first = ringUp($ctx, $ctx['crate'], 1, 10000);

    test()->postJson("/api/pos/sales/{$first['id']}/return", [
        'items'         => [['product_id' => $ctx['product']->id, 'quantity' => 12]],
        'refund_method' => 'cash',
    ])->assertSuccessful();

    ringUp($ctx, $ctx['crate'], 1, 10000);

    // One crate really sold, at ₦1,000 profit — on every screen.
    expect(todaysSummary($ctx)['profit'])->toBe(1000.0)
        ->and(todaysPnl($ctx)['net_profit'])->toBe(1000.0)
        ->and(array_sum(app(SalesReportService::class)->dailySeries($ctx['vendor']->id, now()->subDay(), now()->addDay())['profit']))
        ->toBe(1000.0);
});

it('a partial refund of half a crate takes back exactly that half\'s cost', function () {
    $ctx = profitShop();
    $sale = ringUp($ctx, $ctx['crate'], 1, 10000);

    test()->postJson("/api/pos/sales/{$sale['id']}/return", [
        'items'         => [['product_id' => $ctx['product']->id, 'quantity' => 6]],
        'refund_method' => 'cash',
    ])->assertSuccessful();

    // Half a crate kept: ₦5,000 sales, ₦4,500 cost, ₦500 profit.
    expect(todaysSummary($ctx)['profit'])->toBe(500.0)
        ->and(todaysPnl($ctx)['product_cost'])->toBe(4500.0);
});

// ═══ Backfill ═══════════════════════════════════════════════════════════

it('backfills old lines from the batch cost, then unit_cost, then purchase history, then today\'s cost', function () {
    $ctx = profitShop();
    $other = Product::create([
        'vendor_id' => $ctx['vendor']->id, 'store_id' => $ctx['vendor']->defaultStore?->id,
        'category_id' => $ctx['product']->category_id, 'name' => 'Biscuit', 'price' => 200,
        'cost_price' => 150, 'stock_quantity' => 0, 'status' => 'published',
    ]);
    StockCostLayer::where('product_id', $other->id)->delete();

    // A purchase of the malt received three days ago at ₦650 a piece.
    $procurement = Procurement::create([
        'vendor_id' => $ctx['vendor']->id, 'supplier_id' => Supplier::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'S'])->id,
        'created_by' => $ctx['owner']->id, 'status' => Procurement::STATUS_APPROVED, 'approved_at' => now()->subDays(3),
        'total_cost' => 6500, 'amount_paid' => 0, 'payment_status' => 'credit', 'payment_method' => 'cash',
    ]);
    ProcurementItem::create(['procurement_id' => $procurement->id, 'product_id' => $ctx['product']->id, 'quantity' => 10, 'unit_cost' => 650, 'selling_price' => 900]);

    $sale = PosSale::create([
        'reference' => 'POS-OLD-'.uniqid(), 'vendor_id' => $ctx['vendor']->id, 'cashier_id' => $ctx['owner']->id,
        'subtotal' => 6700, 'discount_amount' => 0, 'vat_amount' => 0, 'total' => 6700,
        'payment_method' => 'cash', 'status' => 'completed', 'completed_at' => now()->subDay(),
    ]);
    $batch = PosSaleItem::create(['pos_sale_id' => $sale->id, 'product_id' => $ctx['product']->id, 'product_name' => 'Malt', 'unit_price' => 900, 'unit_cost' => 700, 'cost_total' => 1380, 'quantity' => 2, 'discount_amount' => 0, 'total' => 1800]);
    $fromLedger = PosSaleItem::create(['pos_sale_id' => $sale->id, 'product_id' => $ctx['product']->id, 'product_name' => 'Malt', 'unit_price' => 900, 'unit_cost' => 700, 'quantity' => 3, 'discount_amount' => 0, 'total' => 2700]);
    $saved = PosSaleItem::create(['pos_sale_id' => $sale->id, 'product_id' => $ctx['product']->id, 'product_name' => 'Malt', 'unit_price' => 900, 'unit_cost' => 700, 'quantity' => 1, 'discount_amount' => 0, 'total' => 900]);
    $history = PosSaleItem::create(['pos_sale_id' => $sale->id, 'product_id' => $ctx['product']->id, 'product_name' => 'Malt', 'unit_price' => 900, 'unit_cost' => null, 'quantity' => 1, 'discount_amount' => 0, 'total' => 900]);
    $current = PosSaleItem::create(['pos_sale_id' => $sale->id, 'product_id' => $other->id, 'product_name' => 'Biscuit', 'unit_price' => 200, 'unit_cost' => null, 'quantity' => 2, 'discount_amount' => 0, 'total' => 400]);

    // A synced sale never wrote its batch cost onto the line, but its stock
    // movement recorded it: 3 pieces for ₦2,040.
    App\Models\InventoryLedger::create([
        'vendor_id' => $ctx['vendor']->id, 'store_id' => $ctx['vendor']->defaultStore?->id,
        'product_id' => $ctx['product']->id, 'transaction_type' => 'pos_sale',
        'quantity_change' => -3, 'cost_total' => 2040, 'reference' => $sale->reference,
    ]);

    // As every line saved before this release looks.
    PosSaleItem::query()->update(['net_total' => null, 'line_cost' => null, 'line_profit' => null, 'cost_source' => null]);

    test()->artisan('sales:backfill-cost', ['--dry-run' => true])->assertSuccessful();
    expect(PosSaleItem::whereNotNull('net_total')->count())->toBe(0);

    test()->artisan('sales:backfill-cost', ['--vendor' => $ctx['vendor']->id])->assertSuccessful();

    expect($batch->fresh()->cost_source)->toBe('batch')
        ->and((float) $batch->fresh()->line_cost)->toBe(1380.0)
        ->and($fromLedger->fresh()->cost_source)->toBe('batch')
        ->and((float) $fromLedger->fresh()->line_cost)->toBe(2040.0)
        // The movement is not touched, nor the line's own record.
        ->and($fromLedger->fresh()->cost_total)->toBeNull()
        ->and($saved->fresh()->cost_source)->toBe('fallback')
        ->and((float) $saved->fresh()->line_cost)->toBe(700.0)
        ->and($history->fresh()->cost_source)->toBe('backfilled_history')
        ->and((float) $history->fresh()->line_cost)->toBe(650.0)
        ->and($current->fresh()->cost_source)->toBe('backfilled_current')
        ->and((float) $current->fresh()->line_cost)->toBe(300.0)
        // unit_cost, the till's own record, is left as it was.
        ->and($history->fresh()->unit_cost)->toBeNull();
});

// ═══ Guards ═════════════════════════════════════════════════════════════

it('finds every unit that sells at or below cost', function () {
    $ctx = profitShop(['wholesale_price' => 700]);
    $ctx['crate']->update(['price' => 8500, 'half_price' => 4600]);

    $problems = collect(PriceBelowCost::check($ctx['product']->fresh()));

    expect($problems->map(fn ($p) => $p['unit'].'/'.$p['price_type'])->all())
        ->toEqualCanonicalizing(['Piece/wholesale', 'Crate/retail'])
        ->and($problems->firstWhere('unit', 'Crate')['cost'])->toBe(9000.0);
});

it('tells the owner when a purchase leaves a crate selling below its new cost', function () {
    $ctx = profitShop();
    $supplier = Supplier::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Brewery']);

    // ₦920 a piece now: the piece price goes up with the purchase, the crate
    // price (₦10,000 for 12 = ₦11,040 of cost) does not.
    $procurement = Procurement::create([
        'vendor_id' => $ctx['vendor']->id, 'supplier_id' => $supplier->id, 'created_by' => $ctx['owner']->id,
        'store_id' => $ctx['vendor']->defaultStore?->id, 'status' => 'pending', 'total_cost' => 11040,
        'amount_paid' => 0, 'payment_status' => 'credit', 'payment_method' => 'cash',
    ]);
    ProcurementItem::create(['procurement_id' => $procurement->id, 'product_id' => $ctx['product']->id, 'quantity' => 12, 'unit_cost' => 920, 'selling_price' => 1100]);

    test()->actingAs($ctx['owner']);
    app(ApproveProcurementAction::class)->execute($procurement, $ctx['vendor']->defaultStore?->id);

    $notice = $ctx['owner']->fresh()->notifications()->latest()->first();

    expect($notice)->not->toBeNull()
        ->and($notice->data['body'])->toContain('Malt Drink')
        ->and($notice->data['body'])->toContain('Crate');
});

it('stays quiet when a purchase leaves every price above cost', function () {
    $ctx = profitShop();
    $supplier = Supplier::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Brewery']);

    $procurement = Procurement::create([
        'vendor_id' => $ctx['vendor']->id, 'supplier_id' => $supplier->id, 'created_by' => $ctx['owner']->id,
        'store_id' => $ctx['vendor']->defaultStore?->id, 'status' => 'pending', 'total_cost' => 9000,
        'amount_paid' => 0, 'payment_status' => 'credit', 'payment_method' => 'cash',
    ]);
    ProcurementItem::create(['procurement_id' => $procurement->id, 'product_id' => $ctx['product']->id, 'quantity' => 12, 'unit_cost' => 750, 'selling_price' => 900]);

    test()->actingAs($ctx['owner']);
    app(ApproveProcurementAction::class)->execute($procurement, $ctx['vendor']->defaultStore?->id);

    expect($ctx['owner']->fresh()->notifications()->count())->toBe(0);
});

it('spots a crate cost typed into the cost-per-piece field', function () {
    $units = [['name' => 'Crate', 'price' => 10000, 'conversion_factor' => 12]];

    expect(PriceBelowCost::packCostWarning(9000, 900, $units, 'piece'))
        ->toBe('This looks like a crate cost. Cost per piece should be about ₦750.00 (₦9,000.00 ÷ 12).')
        ->and(PriceBelowCost::packCostWarning(750, 900, $units, 'piece'))->toBeNull()
        ->and(PriceBelowCost::packCostWarning(null, 900, $units, 'piece'))->toBeNull()
        ->and(PriceBelowCost::packCostWarning(9000, 900, [], 'piece'))
        ->toStartWith('This is more than the selling price per piece.');
});
