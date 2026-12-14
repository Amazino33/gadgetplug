<?php

use App\Actions\Inventory\AdjustStockAction;
use App\Filament\Vendor\Resources\Products\Pages\EditProduct;
use App\Filament\Vendor\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\InventoryLedger;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\Product;
use App\Models\ProductStoreStock;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Products\ProductRemoval;
use Database\Seeders\VendorPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// Delete on a product that has been used archives it instead, so its sales,
// stock and purchase records survive; only a never-used product is deleted.

function removalShop(): array
{
    (new VendorPermissionsSeeder())->run();

    $owner    = User::factory()->create();
    $vendor   = Vendor::create(['user_id' => $owner->id, 'name' => 'Removal Test Shop']);
    $category = Category::create(['name' => 'Drinks']);

    return compact('owner', 'vendor', 'category');
}

function removalProduct(array $shop, string $name, array $extra = []): Product
{
    return Product::create(array_merge([
        'vendor_id'   => $shop['vendor']->id,
        'category_id' => $shop['category']->id,
        'name'        => $name,
        'price'       => 1500,
        'cost_price'  => 1000,
        'status'      => 'published',
    ], $extra));
}

function removalSale(array $shop, Product $product): PosSaleItem
{
    $sale = PosSale::create([
        'reference'       => 'R-' . $product->id,
        'vendor_id'       => $shop['vendor']->id,
        'cashier_id'      => $shop['owner']->id,
        'subtotal'        => 1500,
        'vat_amount'      => 0,
        'total'           => 1500,
        'payment_method'  => 'cash',
        'amount_tendered' => 1500,
        'status'          => 'completed',
        'synced'          => true,
        'completed_at'    => now(),
    ]);

    return PosSaleItem::create([
        'pos_sale_id'  => $sale->id,
        'product_id'   => $product->id,
        'product_name' => $product->name,
        'unit_price'   => 1500,
        'quantity'     => 1,
        'total'        => 1500,
    ]);
}

function removalStock(Product $product, int $units): void
{
    app(AdjustStockAction::class)->execute(
        productId: $product->id,
        quantityChanged: $units,
        transactionType: 'stock_adjustment',
        description: 'Opening stock',
    );
}

function actAsRemovalOwner(array $shop, ?User $user = null): void
{
    test()->actingAs($user ?? $shop['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($shop['vendor']);
}

test('a product that has never been used is deleted for good', function () {
    $shop = removalShop();
    $product = removalProduct($shop, 'Typo Product');

    $result = app(ProductRemoval::class)->remove(collect([$product]));

    expect($result['deleted'])->toBe(1)
        ->and($result['archived'])->toBe(0)
        ->and(Product::find($product->id))->toBeNull();
});

test('a product that has been sold is archived, not deleted, and its sale line survives', function () {
    $shop = removalShop();
    $product = removalProduct($shop, 'Peak Milk 400g');
    $line = removalSale($shop, $product);

    $plan = app(ProductRemoval::class)->plan(collect([$product]))[0];
    expect($plan['action'])->toBe(ProductRemoval::ARCHIVE)
        ->and($plan['reasons'])->toContain('sold once');

    $result = app(ProductRemoval::class)->remove(collect([$product]));

    expect($result['deleted'])->toBe(0)
        ->and($result['archived'])->toBe(1)
        ->and($product->fresh()->status)->toBe('archived')
        ->and(PosSaleItem::find($line->id))->not->toBeNull();
});

test('a product with stock on hand is archived, and the plan says how much and what it is worth', function () {
    $shop = removalShop();
    $product = removalProduct($shop, 'Malt Drink');
    removalStock($product, 12);

    $plan = app(ProductRemoval::class)->plan(collect([$product->fresh()]))[0];

    expect($plan['action'])->toBe(ProductRemoval::ARCHIVE)
        ->and((float) $plan['stock'])->toEqual(12.0)
        ->and($plan['stock_value'])->toEqualWithDelta(12000.0, 0.01)
        ->and($plan['reasons'])->toContain('12 in stock');
});

test('archiving can write the stock off, recorded as a stock adjustment', function () {
    $shop = removalShop();
    $product = removalProduct($shop, 'Expired Yoghurt');
    removalStock($product, 5);

    $result = app(ProductRemoval::class)->remove(collect([$product->fresh()]), writeOffStock: true, userId: $shop['owner']->id);

    expect($result['archived'])->toBe(1)
        ->and((float) $result['written_off'])->toEqual(5.0)
        ->and((float) ProductStoreStock::where('product_id', $product->id)->sum('quantity'))->toEqual(0.0)
        ->and(InventoryLedger::where('product_id', $product->id)->where('reason_code', ProductRemoval::WRITE_OFF_REASON)->exists())->toBeTrue();
});

test('without the write-off, archiving leaves the stock where it is', function () {
    $shop = removalShop();
    $product = removalProduct($shop, 'Biscuits');
    removalStock($product, 7);

    app(ProductRemoval::class)->remove(collect([$product->fresh()]));

    expect($product->fresh()->status)->toBe('archived')
        ->and((float) ProductStoreStock::where('product_id', $product->id)->sum('quantity'))->toEqual(7.0);
});

test('an archived product with history stays archived when deleted again', function () {
    $shop = removalShop();
    $product = removalProduct($shop, 'Old Soap', ['status' => 'archived']);
    removalSale($shop, $product);

    $result = app(ProductRemoval::class)->remove(collect([$product]));

    expect($result['kept'])->toBe(1)
        ->and(Product::find($product->id))->not->toBeNull();
});

test('the list deletes the unused and archives the used in one go, and says so', function () {
    $shop = removalShop();
    $unused = removalProduct($shop, 'Never Used');
    $sold = removalProduct($shop, 'Sold Before');
    removalSale($shop, $sold);
    actAsRemovalOwner($shop);

    $page = Livewire::test(ListProducts::class);

    $plan = $page->instance()->removalPlan([$unused->id, $sold->id]);
    expect($plan['ok'])->toBeTrue()
        ->and($plan['delete'])->toBe(1)
        ->and($plan['archive'])->toBe(1);

    $result = $page->instance()->removeProducts([$unused->id, $sold->id]);

    expect($result['deleted'])->toBe(1)
        ->and($result['archived'])->toBe(1)
        ->and(Product::find($unused->id))->toBeNull()
        ->and($sold->fresh()->status)->toBe('archived');
});

test('the old single and bulk delete calls no longer fail on a sold product', function () {
    $shop = removalShop();
    $sold = removalProduct($shop, 'Sold Widget');
    removalSale($shop, $sold);
    $other = removalProduct($shop, 'Other Sold');
    removalSale($shop, $other);
    actAsRemovalOwner($shop);

    Livewire::test(ListProducts::class)->call('deleteProduct', $sold->id)->assertHasNoErrors();
    Livewire::test(ListProducts::class)->set('selected', [$other->id])->call('deleteSelected');

    expect($sold->fresh()->status)->toBe('archived')
        ->and($other->fresh()->status)->toBe('archived');
});

test('restore brings an archived product back as a draft', function () {
    $shop = removalShop();
    $product = removalProduct($shop, 'Back Again', ['status' => 'archived']);
    actAsRemovalOwner($shop);

    $result = Livewire::test(ListProducts::class)->instance()->restoreProducts([$product->id]);

    expect($result['restored'])->toBe(1)
        ->and($product->fresh()->status)->toBe('draft');
});

test('someone without delete permission can neither see the plan nor remove', function () {
    $shop = removalShop();
    $product = removalProduct($shop, 'Protected');
    $staff = User::factory()->create();
    $shop['vendor']->users()->attach($staff->id);
    App\Services\VendorRoles::seedFor($shop['vendor']);
    setPermissionsTeamId($shop['vendor']->id);
    $staff->assignRole('storekeeper'); // sees products, may not delete them
    actAsRemovalOwner($shop, $staff);

    $page = Livewire::test(ListProducts::class);

    expect($page->instance()->removalPlan([$product->id])['ok'])->toBeFalse()
        ->and($page->instance()->removeProducts([$product->id])['ok'])->toBeFalse()
        ->and(Product::find($product->id))->not->toBeNull();
});

test('a barcode held by an archived product says so, and offers that product back', function () {
    $shop = removalShop();
    $old = removalProduct($shop, 'Archived Juice', ['barcode' => '6001234500011', 'status' => 'archived']);
    actAsRemovalOwner($shop);

    $check = Livewire::test(ListProducts::class)->instance()->checkQuickBarcode('6001234500011');

    expect($check['message'])->toContain('archived')
        ->and($check['archived'])->toBe(['id' => $old->id, 'name' => 'Archived Juice']);
});

test('a barcode held by a live product is reported as before, with nothing to restore', function () {
    $shop = removalShop();
    removalProduct($shop, 'Live Juice', ['barcode' => '6001234500028']);
    actAsRemovalOwner($shop);

    $check = Livewire::test(ListProducts::class)->instance()->checkQuickBarcode('6001234500028');

    expect($check['message'])->toBe('Already used by Live Juice.')
        ->and($check['archived'])->toBeNull();
});

test('Delete on the full product page archives a sold product instead of failing', function () {
    $shop = removalShop();
    $product = removalProduct($shop, 'Page Product');
    removalSale($shop, $product);
    actAsRemovalOwner($shop);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->callAction('delete')
        ->assertHasNoErrors();

    expect($product->fresh()->status)->toBe('archived');
});

test('Delete on the full product page deletes a never-used product', function () {
    $shop = removalShop();
    $product = removalProduct($shop, 'Page Typo');
    actAsRemovalOwner($shop);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->callAction('delete');

    expect(Product::find($product->id))->toBeNull();
});
