<?php

use App\Filament\Vendor\Resources\Products\Pages\CreateProduct;
use App\Filament\Vendor\Resources\Products\Pages\EditProduct;
use App\Filament\Vendor\Resources\Products\Pages\ListProducts;
use App\Filament\Vendor\Resources\Products\Pages\ViewProduct;
use App\Models\Category;
use App\Models\Product;
use App\Models\Tag;
use App\Models\User;
use App\Models\Vendor;
use Database\Factories\ProductFactory;
use Database\Seeders\VendorPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function setUpProductVendor(): array
{
    (new VendorPermissionsSeeder)->run();

    $owner = User::factory()->create();
    $vendor = Vendor::create(['user_id' => $owner->id, 'name' => 'Pricing Test Store', 'online_sales_enabled' => true]);
    $category = Category::create(['name' => 'Test Category', 'vendor_id' => $vendor->id]);

    return compact('owner', 'vendor', 'category');
}

test('profit, margin, and markup are computed correctly when cost price is set', function () {
    $data = setUpProductVendor();

    $product = Product::create([
        'vendor_id' => $data['vendor']->id,
        'category_id' => $data['category']->id,
        'name' => 'Test Widget',
        'price' => 5000,
        'cost_price' => 3850,
        'stock_quantity' => 10,
        'status' => 'published',
    ]);

    expect($product->profit)->toEqualWithDelta(1150.0, 0.001)
        ->and($product->margin_percent)->toEqualWithDelta(23.0, 0.01)
        ->and($product->markup_percent)->toEqualWithDelta(29.87, 0.01);
});

test('profit, margin, and markup are null when cost price is missing, never faked', function () {
    $data = setUpProductVendor();

    $product = Product::create([
        'vendor_id' => $data['vendor']->id,
        'category_id' => $data['category']->id,
        'name' => 'No Cost Widget',
        'price' => 5000,
        'cost_price' => null,
        'stock_quantity' => 10,
        'status' => 'published',
    ]);

    expect($product->cost_price)->toBeNull()
        ->and($product->profit)->toBeNull()
        ->and($product->margin_percent)->toBeNull()
        ->and($product->markup_percent)->toBeNull();
});

test('the create form still blocks a selling price at or below cost price when cost price is visible', function () {
    $data = setUpProductVendor();

    $this->actingAs($data['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($data['vendor']);

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'category_id' => $data['category']->id,
            'name' => 'Underpriced Widget',
            'cost_price' => 3000,
            'price' => 3000,
        ])
        ->call('create')
        ->assertHasFormErrors(['price']);

    expect(Product::where('name', 'Underpriced Widget')->exists())->toBeFalse();
});

test('the create form allows a price above cost price when cost price is visible', function () {
    $data = setUpProductVendor();

    $this->actingAs($data['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($data['vendor']);

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'category_id' => $data['category']->id,
            'name' => 'Properly Priced Widget',
            'cost_price' => 3000,
            'price' => 3001,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Product::where('name', 'Properly Priced Widget')->first())
        ->not->toBeNull();
});

test('margin percent does not divide by zero when price is zero', function () {
    $data = setUpProductVendor();

    $product = Product::create([
        'vendor_id' => $data['vendor']->id,
        'category_id' => $data['category']->id,
        'name' => 'Free Sample',
        'price' => 0,
        'cost_price' => 100,
        'stock_quantity' => 10,
        'status' => 'published',
    ]);

    expect($product->margin_percent)->toBeNull();
});

test('the products list page defaults to table view and can switch to grid', function () {
    $data = setUpProductVendor();

    $this->actingAs($data['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($data['vendor']);

    $component = Livewire::test(ListProducts::class);

    expect($component->get('displayMode'))->toBe('table');

    $component->set('displayMode', 'grid');
    expect($component->get('displayMode'))->toBe('grid');
});

test('the products table renders real rows in both table and grid mode without error', function () {
    $data = setUpProductVendor();

    Product::create([
        'vendor_id' => $data['vendor']->id,
        'category_id' => $data['category']->id,
        'name' => 'Table Render Widget',
        'sku' => 'TRW-001',
        'brand' => 'Acme',
        'price' => 4000,
        'cost_price' => 2500,
        'stock_quantity' => 5,
        'status' => 'published',
    ]);

    $this->actingAs($data['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($data['vendor']);

    Livewire::test(ListProducts::class)
        ->assertOk()
        ->assertSee('Table Render Widget')
        ->assertSee('Test Category · Acme')
        ->set('displayMode', 'grid')
        ->assertOk()
        ->assertSee('Table Render Widget');
});

test('grid mode renders a real multi-column CSS grid, and table mode does not', function () {
    // The Products list is now a fully custom Blade view (not Filament's
    // Table/contentGrid) specifically because that component's config gets
    // cached during the request's boot phase, before a live property update
    // takes effect — so a live click never saw the new mode in time. This
    // guards against that regression reappearing.
    $data = setUpProductVendor();

    Product::create([
        'vendor_id' => $data['vendor']->id,
        'category_id' => $data['category']->id,
        'name' => 'Grid Regression Widget',
        'price' => 1000,
        'cost_price' => 500,
        'stock_quantity' => 5,
        'status' => 'published',
    ]);

    $this->actingAs($data['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($data['vendor']);

    // The page the server draws first (shown until the list in the browser
    // starts; that one carries both layouts and switches between them).
    $firstPage = fn (string $html) => Str::before(Str::after($html, 'data-first-page>'), 'x-show="waitingForAll"');

    $tableHtml = $firstPage(Livewire::test(ListProducts::class)->html());
    expect($tableHtml)->not->toContain('sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4');

    $gridHtml = $firstPage(Livewire::test(ListProducts::class, ['displayMode' => 'grid'])->html());
    expect($gridHtml)->toContain('sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4');
});

test('search filters products by name or SKU', function () {
    $data = setUpProductVendor();

    Product::create([
        'vendor_id' => $data['vendor']->id, 'category_id' => $data['category']->id,
        'name' => 'Findable Widget', 'sku' => 'FW-1', 'price' => 100, 'status' => 'published',
    ]);
    Product::create([
        'vendor_id' => $data['vendor']->id, 'category_id' => $data['category']->id,
        'name' => 'Other Product', 'sku' => 'OP-2', 'price' => 200, 'status' => 'published',
    ]);

    $this->actingAs($data['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($data['vendor']);

    Livewire::test(ListProducts::class)
        ->set('search', 'Findable')
        ->assertSee('Findable Widget')
        ->assertDontSee('Other Product');
});

test('deleting a single product removes it', function () {
    $data = setUpProductVendor();

    $product = Product::create([
        'vendor_id' => $data['vendor']->id, 'category_id' => $data['category']->id,
        'name' => 'Doomed Widget', 'price' => 100, 'status' => 'published',
    ]);

    $this->actingAs($data['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($data['vendor']);

    Livewire::test(ListProducts::class)->call('deleteProduct', $product->id);

    expect(Product::find($product->id))->toBeNull();
});

test('bulk delete removes only the selected products', function () {
    $data = setUpProductVendor();

    $keep = Product::create([
        'vendor_id' => $data['vendor']->id, 'category_id' => $data['category']->id,
        'name' => 'Keep Widget', 'price' => 100, 'status' => 'published',
    ]);
    $delete = Product::create([
        'vendor_id' => $data['vendor']->id, 'category_id' => $data['category']->id,
        'name' => 'Delete Widget', 'price' => 100, 'status' => 'published',
    ]);

    $this->actingAs($data['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($data['vendor']);

    Livewire::test(ListProducts::class)
        ->set('selected', [$delete->id])
        ->call('deleteSelected');

    expect(Product::find($keep->id))->not->toBeNull()
        ->and(Product::find($delete->id))->toBeNull();
});

test('the product view page shows pricing and stock data', function () {
    $data = setUpProductVendor();

    $product = Product::create([
        'vendor_id' => $data['vendor']->id,
        'category_id' => $data['category']->id,
        'name' => 'Viewable Widget',
        'sku' => 'VW-001',
        'price' => 5000,
        'cost_price' => 3850,
        'stock_quantity' => 10,
        'reserved_stock' => 2,
        'status' => 'published',
    ]);

    $this->actingAs($data['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($data['vendor']);

    Livewire::test(ViewProduct::class, ['record' => $product->getRouteKey()])
        ->assertOk()
        ->assertSee('Viewable Widget')
        ->assertSee('VW-001')
        ->assertSee('₦3,850.00')
        ->assertSee('₦5,000.00');
});

test('is_low_stock respects each product\'s own threshold, not a hardcoded number', function () {
    $data = setUpProductVendor();

    $customThreshold = Product::create([
        'vendor_id' => $data['vendor']->id, 'category_id' => $data['category']->id,
        'name' => 'Custom Threshold Widget', 'price' => 100, 'status' => 'published',
        'stock_quantity' => 8, 'reserved_stock' => 0, 'low_stock_threshold' => 10,
    ]);
    $defaultThreshold = Product::create([
        'vendor_id' => $data['vendor']->id, 'category_id' => $data['category']->id,
        'name' => 'Default Threshold Widget', 'price' => 100, 'status' => 'published',
        'stock_quantity' => 8, 'reserved_stock' => 0,
    ]);

    // 8 available: below a threshold of 10, but not below the default of 5.
    expect($customThreshold->is_low_stock)->toBeTrue()
        ->and($defaultThreshold->is_low_stock)->toBeFalse();
});

test('is_low_stock is false when out of stock — that is its own distinct state', function () {
    $data = setUpProductVendor();

    $product = Product::create([
        'vendor_id' => $data['vendor']->id, 'category_id' => $data['category']->id,
        'name' => 'Empty Widget', 'price' => 100, 'status' => 'published',
        'stock_quantity' => 0, 'reserved_stock' => 0,
    ]);

    expect($product->is_low_stock)->toBeFalse()
        ->and($product->available_stock)->toBe(0);
});

test('visibleOnline excludes products hidden from the storefront', function () {
    $data = setUpProductVendor();

    // Photo on both, so the only difference under test is show_online
    // (the photo rule has its own tests in Storefront/PhotoRequirementTest).
    $onlineProduct = ProductFactory::new()->withPhoto()->create([
        'vendor_id' => $data['vendor']->id, 'category_id' => $data['category']->id,
        'name' => 'Online Widget', 'price' => 100, 'status' => 'published', 'show_online' => true,
    ]);
    $hiddenProduct = ProductFactory::new()->withPhoto()->create([
        'vendor_id' => $data['vendor']->id, 'category_id' => $data['category']->id,
        'name' => 'Hidden Widget', 'price' => 100, 'status' => 'published', 'show_online' => false,
    ]);

    $visibleIds = Product::visibleOnline()->pluck('id');

    expect($visibleIds)->toContain($onlineProduct->id)
        ->not->toContain($hiddenProduct->id);
});

test('visibleInPos excludes products hidden from POS', function () {
    $data = setUpProductVendor();

    $posProduct = Product::create([
        'vendor_id' => $data['vendor']->id, 'category_id' => $data['category']->id,
        'name' => 'POS Widget', 'price' => 100, 'status' => 'published', 'show_in_pos' => true,
    ]);
    $onlineOnlyProduct = Product::create([
        'vendor_id' => $data['vendor']->id, 'category_id' => $data['category']->id,
        'name' => 'Online Only Widget', 'price' => 100, 'status' => 'published', 'show_in_pos' => false,
    ]);

    $visibleIds = Product::visibleInPos()->pluck('id');

    expect($visibleIds)->toContain($posProduct->id)
        ->not->toContain($onlineOnlyProduct->id);
});

test('a product can be tagged and tags are scoped per vendor', function () {
    $data = setUpProductVendor();

    $product = Product::create([
        'vendor_id' => $data['vendor']->id, 'category_id' => $data['category']->id,
        'name' => 'Tagged Widget', 'price' => 100, 'status' => 'published',
    ]);

    $tag = Tag::create(['vendor_id' => $data['vendor']->id, 'name' => 'Premium']);
    $product->tags()->attach($tag);

    expect($product->fresh()->tags->pluck('name')->all())->toBe(['Premium'])
        ->and($tag->vendor_id)->toBe($data['vendor']->id);
});

test('the product edit form renders with the new pricing, inventory, channel, and tag fields', function () {
    $data = setUpProductVendor();

    $product = Product::create([
        'vendor_id' => $data['vendor']->id, 'category_id' => $data['category']->id,
        'name' => 'Editable Widget', 'price' => 5000, 'cost_price' => 3000,
        'status' => 'published', 'low_stock_threshold' => 7,
    ]);

    $this->actingAs($data['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($data['vendor']);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->assertOk()
        ->assertFormSet(['name' => 'Editable Widget', 'low_stock_threshold' => 7, 'show_online' => true, 'show_in_pos' => true]);
});
