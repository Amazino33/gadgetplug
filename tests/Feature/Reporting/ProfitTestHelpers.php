<?php

// Shared by the Sales & Profit tests: a drinks shop and the till.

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

/**
 * A drinks shop: a piece costs ₦750 and sells for ₦900; a crate of 12 sells
 * for ₦10,000 (₦5,000 the half). Halves are on.
 */
if (! function_exists('profitShop')) {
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
}
