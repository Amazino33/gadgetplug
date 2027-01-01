<?php

use App\Filament\Vendor\Pages\SalesByCategory;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductStoreStock;
use App\Models\StockCostLayer;
use App\Models\User;
use App\Services\Reporting\CategoryReport;
use App\Services\Reporting\SalesProfit\SalesProfitFilters;
use App\Services\Reporting\SalesProfit\SalesProfitReport;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Features\SupportLazyLoading\SupportLazyLoading;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

require_once __DIR__.'/../Reporting/ProfitTestHelpers.php';

// Reports → By category: each of the shop's categories, from the same sold
// lines as Sales & Profit, rolled up from sub-categories into their parent.

beforeEach(function () {
    SupportLazyLoading::$disableWhileTesting = true;
});

function sbcFilters(array $ctx, array $changes = []): SalesProfitFilters
{
    return new SalesProfitFilters(...array_merge([
        'vendorId' => $ctx['vendor']->id,
        'from' => now()->subDay()->toImmutable(),
        'to' => now()->addDay()->toImmutable(),
    ], $changes));
}

function sbcCategory(array $ctx, string $name, ?Category $parent = null): Category
{
    return Category::create(['name' => $name, 'vendor_id' => $ctx['vendor']->id, 'parent_id' => $parent?->id]);
}

function sbcProduct(array $ctx, Category $category, string $name, float $price, ?float $cost, array $extra = []): Product
{
    $product = Product::create(array_merge([
        'vendor_id' => $ctx['vendor']->id, 'store_id' => $ctx['vendor']->defaultStore?->id,
        'category_id' => $category->id, 'name' => $name, 'price' => $price, 'cost_price' => $cost,
        'allow_pos_price_override' => false, 'stock_quantity' => 100, 'status' => 'published', 'show_in_pos' => true,
    ], $extra));

    StockCostLayer::where('product_id', $product->id)->delete();
    StockCostLayer::create([
        'product_id' => $product->id, 'store_id' => ProductStoreStock::where('product_id', $product->id)->value('store_id'),
        'unit_cost' => $cost, 'quantity_received' => 100, 'quantity_remaining' => 100, 'received_at' => now()->subDay(),
    ]);

    return $product;
}

function sbcSell(array $ctx, Product $product, int|float $qty, float $price): void
{
    Sanctum::actingAs($ctx['owner']);

    test()->postJson('/api/pos/sales', [
        'vendor_id' => $ctx['vendor']->id,
        'items' => [['product_id' => $product->id, 'product_name' => $product->name, 'unit_price' => $price, 'quantity' => $qty]],
        'payment_method' => 'cash',
        'amount_tendered' => 1000000,
        'vat_rate' => 0,
    ])->assertSuccessful();
}

function sbcPage(array $ctx, User $as): void
{
    test()->actingAs($as, 'web');
    auth()->shouldUse('web');
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($ctx['vendor']);
}

/** A mixed shop: Food › Rice and Food › Beans, a product straight in Food, Drinks, and one with no cost. */
function sbcShop(): array
{
    $ctx = profitShop();
    $food = sbcCategory($ctx, 'Food');
    $rice = sbcCategory($ctx, 'Rice', $food);
    $beans = sbcCategory($ctx, 'Beans', $food);
    $drinks = sbcCategory($ctx, 'Drinks');

    $ctx['cats'] = compact('food', 'rice', 'beans', 'drinks');
    $ctx['p'] = [
        'rice' => sbcProduct($ctx, $rice, 'Rice 5kg', 5000, 4000),
        'beans' => sbcProduct($ctx, $beans, 'Beans 1kg', 1500, 1600),   // sells at a loss
        'garri' => sbcProduct($ctx, $food, 'Garri', 1000, 700),          // straight in Food
        'coke' => sbcProduct($ctx, $drinks, 'Coke', 300, null),         // no cost
    ];

    sbcSell($ctx, $ctx['p']['rice'], 2, 5000);   // 10,000 sales, 2,000 profit
    sbcSell($ctx, $ctx['p']['beans'], 3, 1500);  // 4,500 sales, −300 profit
    sbcSell($ctx, $ctx['p']['garri'], 1, 1000);  // 1,000 sales, 300 profit
    sbcSell($ctx, $ctx['p']['coke'], 10, 300);   // 3,000 sales, no cost

    return $ctx;
}

test('the totals are exactly Sales & Profit\'s for the same period and branch', function () {
    $ctx = sbcShop();
    sbcSell($ctx, $ctx['product'], 4, 900);   // the helper shop's own product, in its own category

    $totals = (new CategoryReport(sbcFilters($ctx)))->build()['totals'];
    $summary = (new SalesProfitReport(sbcFilters($ctx)))->summary();

    expect($totals['sales'])->toBe($summary['sales'])
        ->and($totals['cost'])->toBe($summary['cost'])
        ->and($totals['profit'])->toBe($summary['profit'])
        ->and($totals['margin'])->toBe($summary['margin']);
});

test('sub-categories roll up into their parent, with what sits straight in the parent shown apart', function () {
    $ctx = sbcShop();

    $rows = collect((new CategoryReport(sbcFilters($ctx)))->build()['rows'])->keyBy('name');
    $food = $rows['Food'];

    expect($food['sales'])->toBe(15500.0)
        ->and($food['profit'])->toBe(2000.0)          // 2,000 − 300 + 300
        ->and(collect($food['children'])->pluck('name')->all())->toBe(['Rice', 'Beans', 'Food'])
        ->and(collect($food['children'])->firstWhere('name', 'Food')['direct'])->toBeTrue()
        ->and(collect($food['children'])->firstWhere('name', 'Beans')['profit'])->toBe(-300.0)
        // Drinks has no sub-categories: nothing to fold out.
        ->and($rows['Drinks']['children'])->toBe([]);
});

test('each category\'s share of sales adds up to the whole, and biggest comes first', function () {
    $ctx = sbcShop();

    $built = (new CategoryReport(sbcFilters($ctx)))->build();
    $rows = collect($built['rows']);

    expect($rows->first()['name'])->toBe('Food')
        ->and(round($rows->sum('share'), 0))->toBe(100.0)
        ->and($rows->firstWhere('name', 'Food')['share'])->toBe(round(15500 / 18500 * 100, 1));
});

test('a category whose sales have no cost shows no margin rather than 0% or 100%', function () {
    $ctx = sbcShop();

    $drinks = collect((new CategoryReport(sbcFilters($ctx)))->build()['rows'])->firstWhere('name', 'Drinks');

    expect($drinks['sales'])->toBe(3000.0)
        ->and($drinks['costed_sales'])->toBe(0.0)
        ->and($drinks['no_cost_sales'])->toBe(3000.0)
        ->and($drinks['margin'])->toBeNull();
});

test('stock on hand and its value at cost are counted per category, archived products left out', function () {
    $ctx = sbcShop();
    sbcProduct($ctx, $ctx['cats']['drinks'], 'Old stock', 100, 50, ['status' => 'archived', 'stock_quantity' => 40]);

    $rows = collect((new CategoryReport(sbcFilters($ctx)))->build()['rows'])->keyBy('name');
    $rice = collect($rows['Food']['children'])->firstWhere('name', 'Rice');

    $riceLeft = (float) Product::find($ctx['p']['rice']->id)->stock_quantity;

    expect($rice['on_hand'])->toBe($riceLeft)
        ->and($rice['stock_value'])->toBe(round($riceLeft * 4000, 2))
        ->and($rows['Drinks']['products'])->toBe(1)                  // the archived one does not count
        ->and($rows['Drinks']['stock_value'])->toBe(0.0);            // Coke has no cost to value it at
});

test('a top-level category lists its sub-categories\' products too, unless asked for its own only', function () {
    $ctx = sbcShop();
    $report = new CategoryReport(sbcFilters($ctx));

    expect(collect($report->products($ctx['cats']['food']->id))->pluck('name')->sort()->values()->all())
        ->toBe(['Beans 1kg', 'Garri', 'Rice 5kg'])
        ->and(collect($report->products($ctx['cats']['food']->id, only: true))->pluck('name')->all())
        ->toBe(['Garri']);
});

test('another shop\'s sales never appear', function () {
    $ctx = sbcShop();
    $other = sbcShop();

    $built = (new CategoryReport(sbcFilters($ctx)))->build();
    $ids = collect($built['rows'])->flatMap(fn ($r) => [$r['id'], ...collect($r['children'])->pluck('id')])->unique();

    expect($built['totals']['sales'])->toBe(18500.0)
        ->and(Category::whereIn('id', $ids)->pluck('vendor_id')->unique()->all())->toBe([$ctx['vendor']->id]);
});

test('the owner sees sales, share, profit and stock value', function () {
    $ctx = sbcShop();
    sbcPage($ctx, $ctx['owner']);

    Livewire::test(SalesByCategory::class)
        ->assertOk()
        ->assertSee('Food')
        ->assertSee('Drinks')
        ->assertSee('Gross profit')
        ->assertSee('Stock value')
        ->assertSee('₦18,500.00');
});

test('a role without profit, sales totals or stock value sees quantities only', function () {
    $ctx = sbcShop();
    $staff = User::factory()->create();
    $ctx['vendor']->users()->attach($staff->id);
    $staff->stores()->attach($ctx['vendor']->defaultStore->id);
    setPermissionsTeamId($ctx['vendor']->id);
    $role = Role::create(['name' => 'r-'.uniqid(), 'guard_name' => 'web', 'team_id' => $ctx['vendor']->id]);
    $role->givePermissionTo(['view_inventory_reports', 'view_other_branches']);
    $staff->assignRole($role);

    sbcPage($ctx, $staff);

    Livewire::test(SalesByCategory::class)
        ->assertOk()
        ->assertSee('Food')
        ->assertSee('Units sold')
        ->assertDontSee('Gross profit')
        ->assertDontSee('Stock value')
        ->assertDontSee('₦18,500.00');
});

test('tapping a category opens its products', function () {
    $ctx = sbcShop();
    sbcPage($ctx, $ctx['owner']);

    Livewire::test(SalesByCategory::class)
        ->call('drill', $ctx['cats']['food']->id)
        ->assertSee('Rice 5kg')
        ->assertSee('Garri')
        ->call('drill', $ctx['cats']['food']->id, true)
        ->assertSee('Food (not in a sub-category)');
});
