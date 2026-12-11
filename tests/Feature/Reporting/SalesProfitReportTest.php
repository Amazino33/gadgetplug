<?php

use App\Actions\Procurement\ApproveProcurementAction;
use App\Filament\Vendor\Pages\SalesAndProfit;
use App\Models\Category;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\Procurement;
use App\Models\ProcurementItem;
use App\Models\Product;
use App\Models\ProductPriceHistory;
use App\Models\ProductStoreStock;
use App\Models\StockCostLayer;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Reporting\SalesProfit\SalesProfitExport;
use App\Services\Reporting\SalesProfit\SalesProfitFilters;
use App\Services\Reporting\SalesProfit\SalesProfitReport;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

require_once __DIR__.'/ProfitTestHelpers.php';

// Sales & Profit, Phase 2: the report. Numbered tests are the brief's
// acceptance tests 6–8 and 10.

beforeEach(function () {
    \Livewire\Features\SupportLazyLoading\SupportLazyLoading::$disableWhileTesting = true;
});

function spReport(array $ctx, array $changes = []): SalesProfitReport
{
    return new SalesProfitReport(new SalesProfitFilters(...array_merge([
        'vendorId' => $ctx['vendor']->id,
        'from'     => now()->subDay()->toImmutable(),
        'to'       => now()->addDay()->toImmutable(),
    ], $changes)));
}

/** Another product in the profit shop, with one batch at its cost. */
function spProduct(array $ctx, string $name, float $price, ?float $cost, array $extra = []): Product
{
    $product = Product::create(array_merge([
        'vendor_id' => $ctx['vendor']->id, 'store_id' => $ctx['vendor']->defaultStore?->id,
        'category_id' => $ctx['product']->category_id, 'name' => $name, 'price' => $price,
        'cost_price' => $cost, 'allow_pos_price_override' => false, 'stock_quantity' => 100,
        'status' => 'published', 'show_in_pos' => true,
    ], $extra));

    StockCostLayer::where('product_id', $product->id)->delete();
    StockCostLayer::create([
        'product_id' => $product->id, 'store_id' => ProductStoreStock::where('product_id', $product->id)->value('store_id'),
        'unit_cost' => $cost, 'quantity_received' => 100, 'quantity_remaining' => 100, 'received_at' => now()->subDay(),
    ]);

    return $product;
}

/** Rings a plain one-line sale of any product, at any price. */
function spSell(array $ctx, Product $product, int|float $qty, float $price, array $sale = []): array
{
    Laravel\Sanctum\Sanctum::actingAs($ctx['owner']);

    return test()->postJson('/api/pos/sales', array_merge([
        'vendor_id'       => $ctx['vendor']->id,
        'items'           => [['product_id' => $product->id, 'product_name' => $product->name, 'unit_price' => $price, 'quantity' => $qty]],
        'payment_method'  => 'cash',
        'amount_tendered' => 1000000,
        'vat_rate'        => 0,
    ], $sale))->assertSuccessful()->json();
}

function spPage(array $ctx, User $as): void
{
    // The till's sales sign in on the API guard; the panel reads 'web'.
    test()->actingAs($as, 'web');
    auth()->shouldUse('web');
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($ctx['vendor']);
}

// ═══ Tab 1: every product, with its status ══════════════════════════════

it('6. lists every product sold, with no top-N limit', function () {
    $ctx = profitShop();

    foreach (range(1, 14) as $n) {
        spSell($ctx, spProduct($ctx, "Item {$n}", 200, 100), 1, 200);
    }

    $distinct = PosSaleItem::distinct()->count('product_id');

    expect($distinct)->toBe(14)
        ->and(spReport($ctx)->productsQuery()->get())->toHaveCount(14)
        ->and(spReport($ctx)->summary()['products'])->toBe(14);
});

it('marks each product Loss, Low margin, No cost or OK, with losses first', function () {
    $ctx = profitShop();

    spSell($ctx, spProduct($ctx, 'Sold below cost', 900, 1000), 1, 900);   // −100
    spSell($ctx, spProduct($ctx, 'Thin margin', 1000, 970), 1, 1000);      // 3%
    spSell($ctx, spProduct($ctx, 'Never costed', 500, null), 1, 500);
    spSell($ctx, spProduct($ctx, 'Healthy', 1000, 600), 1, 1000);          // 40%

    $rows = spReport($ctx, ['lowMargin' => 5.0])->productsQuery()->get();

    expect($rows->pluck('status', 'product')->all())->toBe([
        'Sold below cost' => 'loss',
        'Thin margin'     => 'low',
        'Healthy'         => 'ok',
        'Never costed'    => 'no_cost',
    ]);

    $counts = spReport($ctx)->statusCounts();
    expect($counts)->toMatchArray(['all' => 4, 'loss' => 1, 'low' => 1, 'no_cost' => 1, 'ok' => 1]);

    $summary = spReport($ctx)->summary();
    expect($summary['loss_lines'])->toBe(1)
        ->and($summary['loss_naira'])->toBe(100.0)
        ->and($summary['low_lines'])->toBe(1)
        ->and($summary['no_cost_lines'])->toBe(1)
        ->and($summary['no_cost_sales'])->toBe(500.0);
});

it('10. every loss line of a bad day shows under the Loss chip', function () {
    $ctx = profitShop();
    $a = spProduct($ctx, 'Loser A', 900, 1000);
    $b = spProduct($ctx, 'Loser B', 450, 500);
    spSell($ctx, $a, 2, 900);
    spSell($ctx, $b, 1, 450);
    spSell($ctx, spProduct($ctx, 'Winner', 1000, 500), 1, 1000);

    $lossLineProducts = PosSaleItem::where('line_profit', '<', 0)->distinct()->pluck('product_id')->sort()->values()->all();
    $underChip = spReport($ctx)->productsQuery('loss')->pluck('product_id')->sort()->values()->all();

    expect($underChip)->toBe($lossLineProducts)->toBe([$a->id, $b->id]);
});

it('drills into every sale line of one product', function () {
    $ctx = profitShop();
    ringUp($ctx, $ctx['crate'], 1, 10000);
    ringUp($ctx, $ctx['crate'], 0.5, 10000);
    ringUp($ctx, $ctx['piece'], 1, 900);

    $crates = spReport($ctx)->productLines($ctx['product']->id, 'Crate')->get();

    expect($crates)->toHaveCount(2)
        ->and($crates->sum('line_profit'))->toEqual(1500.0);
});

// ═══ Totals ═════════════════════════════════════════════════════════════

it('7. totals match the receipts, whole-cart discounts included', function () {
    $ctx = profitShop();
    // A shop that lets cashiers negotiate, so a cart discount is allowed.
    $other = spProduct($ctx, 'Biscuit', 500, 300, ['allow_pos_price_override' => true]);

    // ₦200 off the whole cart, approved by the owner as the till would ask.
    $token = app(App\Services\Pos\DiscountApproval::class)->issue($ctx['vendor']->id, 'SP-CART-1', $ctx['owner']->id, 'fixed', 200)['token'];
    spSell($ctx, $other, 4, 500, [
        'offline_id' => 'SP-CART-1', 'discount_amount' => 200, 'discount_type' => 'fixed',
        'discount_scope' => 'cart', 'discount_approval' => $token,
    ]);
    ringUp($ctx, $ctx['crate'], 1, 10000);

    $receipts = (float) PosSale::query()->selectRaw('SUM(subtotal - discount_amount) as t')->value('t');
    $report = spReport($ctx);

    expect($report->summary()['sales'])->toBe(round($receipts, 2))
        ->and(round((float) $report->productsQuery()->get()->sum('sales'), 2))->toBe(round($receipts, 2))
        ->and(round((float) $report->salesQuery()->get()->sum('total'), 2))->toBe(round($receipts, 2))
        ->and($report->summary()['receipts'])->toBe(2);
});

it('takes refunds off the profit after refunds, as the dashboard does', function () {
    $ctx = profitShop();
    $sale = ringUp($ctx, $ctx['crate'], 1, 10000);
    ringUp($ctx, $ctx['crate'], 1, 10000);

    test()->postJson("/api/pos/sales/{$sale['id']}/return", [
        'items' => [['product_id' => $ctx['product']->id, 'quantity' => 12]], 'refund_method' => 'cash',
    ])->assertSuccessful();

    $summary = spReport($ctx)->summary();
    $dashboard = app(App\Services\Reporting\SalesReportService::class)->summary($ctx['vendor']->id, now()->subDay(), now()->addDay());

    expect($summary['profit'])->toBe(2000.0)
        ->and($summary['refunds'])->toBe(10000.0)
        ->and($summary['profit_after_refunds'])->toBe(1000.0)
        ->and($summary['profit_after_refunds'])->toBe($dashboard['profit']);
});

// ═══ Filters ════════════════════════════════════════════════════════════

it('narrows by cashier, unit sold and time of day', function () {
    $ctx = profitShop();
    ringUp($ctx, $ctx['crate'], 1, 10000);
    ringUp($ctx, $ctx['piece'], 2, 900);

    expect(spReport($ctx, ['unit' => 'Crate'])->summary()['sales'])->toBe(10000.0)
        ->and(spReport($ctx, ['cashierId' => $ctx['owner']->id])->summary()['lines'])->toBe(2)
        ->and(spReport($ctx, ['cashierId' => $ctx['owner']->id + 999])->summary()['lines'])->toBe(0);

    $nowLagos = now('Africa/Lagos');
    $around = ['timeFrom' => $nowLagos->copy()->subMinutes(5)->format('H:i'), 'timeTo' => $nowLagos->copy()->addMinutes(5)->format('H:i')];
    $away = ['timeFrom' => $nowLagos->copy()->addHours(2)->format('H:i'), 'timeTo' => $nowLagos->copy()->addHours(3)->format('H:i')];

    expect(spReport($ctx, $around)->summary()['lines'])->toBe(2)
        ->and(spReport($ctx, $away)->summary()['lines'])->toBe(0);
});

// ═══ Tab 3 and 4 ════════════════════════════════════════════════════════

it('price check lists units below today\'s cost and products with no cost', function () {
    $ctx = profitShop();
    $ctx['crate']->update(['price' => 8000]);              // 12 × 750 = 9,000
    spProduct($ctx, 'No cost yet', 300, null);
    spProduct($ctx, 'Fine', 300, 100);

    $rows = spReport($ctx)->priceCheck();

    expect($rows->map(fn ($r) => $r['product'].'/'.$r['unit'].'/'.$r['status'])->all())
        ->toBe(['Malt Drink/Crate/loss', 'No cost yet/Piece/no_cost'])
        ->and($rows->first()['difference'])->toBe(-1000.0);
});

it('records price changes with their source, and flags a cost rise nobody repriced', function () {
    $ctx = profitShop();
    $supplier = Supplier::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Brewery']);
    $procurement = Procurement::create([
        'vendor_id' => $ctx['vendor']->id, 'supplier_id' => $supplier->id, 'created_by' => $ctx['owner']->id,
        'store_id' => $ctx['vendor']->defaultStore?->id, 'status' => 'pending', 'total_cost' => 9600,
        'amount_paid' => 0, 'payment_status' => 'credit', 'payment_method' => 'cash',
    ]);
    ProcurementItem::create(['procurement_id' => $procurement->id, 'product_id' => $ctx['product']->id, 'quantity' => 12, 'unit_cost' => 800, 'selling_price' => 950]);

    test()->actingAs($ctx['owner']);
    app(ApproveProcurementAction::class)->execute($procurement, $ctx['vendor']->defaultStore?->id);

    $row = ProductPriceHistory::sole();

    expect($row->source)->toBe('purchase')
        ->and($row->reference)->toBe($procurement->reference)
        ->and((float) $row->old_cost)->toBe(750.0)
        ->and((float) $row->new_cost)->toBe(800.0)
        ->and((float) $row->new_price)->toBe(950.0)
        ->and($row->user_id)->toBe($ctx['owner']->id);

    // The piece price moved with the purchase; the crate's did not.
    $flags = spReport($ctx)->unchangedAfterCostRise(spReport($ctx)->priceChangesQuery()->get());
    expect($flags[$row->id])->toBe(['Crate']);

    // Repricing the crate clears it, and is recorded as an edit.
    $ctx['crate']->update(['price' => 11500]);
    $flags = spReport($ctx)->unchangedAfterCostRise(spReport($ctx)->priceChangesQuery()->get());

    expect($flags)->toBe([])
        ->and(ProductPriceHistory::latest('id')->first()->source)->toBe('edit');
});

// ═══ Export ═════════════════════════════════════════════════════════════

it('exports the tab with every row and a totals row', function () {
    $ctx = profitShop();
    ringUp($ctx, $ctx['crate'], 1, 10000);
    ringUp($ctx, $ctx['piece'], 1, 900);

    [$header, $rows, $totals] = (new SalesProfitExport(spReport($ctx), true, true))->table('products');

    expect($header)->toContain('Profit ₦')
        ->and($rows)->toHaveCount(2)
        ->and($totals[0])->toBe('TOTAL')
        ->and($totals[array_search('Sales ₦', $header)])->toBe(10900.0)
        ->and($totals[array_search('Profit ₦', $header)])->toBe(1150.0);
});

// ═══ Permissions ════════════════════════════════════════════════════════

it('8. staff without the profit and cost permissions see neither, on screen or in the export', function () {
    $ctx = profitShop();
    ringUp($ctx, $ctx['crate'], 1, 10000);

    $staff = User::factory()->create();
    $ctx['vendor']->users()->attach($staff->id);
    $staff->stores()->attach($ctx['vendor']->defaultStore->id);
    setPermissionsTeamId($ctx['vendor']->id);
    $role = Role::create(['name' => 'sp-'.uniqid(), 'guard_name' => 'web', 'team_id' => $ctx['vendor']->id]);
    $role->givePermissionTo(['view_inventory_reports']);
    $staff->assignRole($role);

    spPage($ctx, $staff);

    Livewire::test(SalesAndProfit::class)
        ->assertOk()
        ->assertSee('Total sales')
        ->assertDontSee('Gross profit')
        ->assertDontSee('Total cost')
        ->assertDontSee('Price check')
        ->assertDontSee('1,000.00');

    [$header] = (new SalesProfitExport(spReport($ctx), false, false))->table('products');
    expect($header)->not->toContain('Profit ₦')->not->toContain('Cost ₦');
});

it('opens on every tab for the owner', function () {
    $ctx = profitShop();
    ringUp($ctx, $ctx['crate'], 1, 10000);
    spPage($ctx, $ctx['owner']);

    $page = Livewire::test(SalesAndProfit::class)
        ->assertOk()
        ->assertSee('Gross profit')
        ->assertSee('Malt Drink')
        ->call('drill', $ctx['product']->id, 'Crate')
        ->assertSee('Every sale of it');

    foreach (['sales', 'price_check', 'price_changes'] as $tab) {
        $page->call('setTab', $tab)->assertOk();
    }

    $page->call('setStatus', 'loss')->assertSet('tab', 'products')->assertSee('Nothing sold matches these filters');
});

it('sorts from the phone sort picker, and ignores a column it does not know', function () {
    $ctx = profitShop();
    ringUp($ctx, $ctx['crate'], 1, 10000);
    spPage($ctx, $ctx['owner']);

    Livewire::test(SalesAndProfit::class)
        ->call('setSort', 'sales:desc')
        ->assertSet('sort', 'sales')
        ->assertSet('dir', 'desc')
        ->call('setSort', 'password:asc')
        ->assertSet('sort', 'sales')
        ->assertSee('More filters');
});
