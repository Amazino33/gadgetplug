<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductStoreStock;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

// The till downloads its whole catalogue once, then only asks what changed:
// on a ten-minute timer and when the cashier presses Refresh. Every full
// download was thousands of products per till, changed or not, on a shared
// server that was running out of room.

function tccShop(): array
{
    $vendor = Vendor::create([
        'user_id' => User::factory()->create()->id,
        'name' => 'Changes '.uniqid(),
        'pos_min_margin_percent' => 0,
    ]);
    $other = Store::create(['vendor_id' => $vendor->id, 'name' => 'Other branch']);

    $cashier = User::factory()->create();
    $vendor->users()->attach($cashier->id);
    $cashier->stores()->attach($vendor->defaultStore->id);

    return [$vendor, $vendor->defaultStore, $other, $cashier];
}

function tccProduct(Vendor $vendor, Store $store, int $qty = 5, array $extra = []): Product
{
    return Product::create(array_merge([
        'vendor_id' => $vendor->id,
        'store_id' => $store->id,
        'category_id' => Category::create(['name' => 'Cat '.uniqid()])->id,
        'name' => 'TECNO SPARK '.uniqid(),
        'sku' => 'SKU-'.strtoupper(uniqid()),
        'price' => 1000,
        'cost_price' => 400,
        'stock_quantity' => $qty,
        'status' => 'published',
        'show_in_pos' => true,
    ], $extra));
}

/** The till's cursor, taken well after the products above were made. */
function tccCursor($test, Vendor $vendor): int
{
    $test->travel(10)->minutes();

    return $test->getJson("/api/pos/products/changes?vendor_id={$vendor->id}")->assertOk()->json('cursor');
}

function tccChanges($test, Vendor $vendor, int $since): array
{
    return $test->getJson("/api/pos/products/changes?vendor_id={$vendor->id}&since={$since}")->assertOk()->json();
}

test('without a cursor it answers the cursor, the total and the build, and no products', function () {
    [$vendor, $home, , $cashier] = tccShop();
    tccProduct($vendor, $home);
    tccProduct($vendor, $home);
    Sanctum::actingAs($cashier, ['pos']);
    $this->freezeTime();

    $answer = $this->getJson("/api/pos/products/changes?vendor_id={$vendor->id}")->assertOk()->json();

    expect($answer['cursor'])->toBe(now()->timestamp)
        ->and($answer['total'])->toBe(2)
        ->and($answer)->toHaveKey('build')
        ->and($answer)->not->toHaveKey('changed');
});

test('a price edited since the cursor comes back, and nothing untouched does', function () {
    [$vendor, $home, , $cashier] = tccShop();
    $edited = tccProduct($vendor, $home);
    $untouched = tccProduct($vendor, $home);
    Sanctum::actingAs($cashier, ['pos']);

    $cursor = tccCursor($this, $vendor);
    $this->travel(5)->minutes();
    $edited->update(['price' => 1500]);

    $answer = tccChanges($this, $vendor, $cursor);

    expect(collect($answer['changed'])->pluck('id')->all())->toBe([$edited->id])
        ->and($answer['changed'][0]['price'])->toEqual(1500)
        ->and($answer['removed'])->toBe([])
        ->and($answer['total'])->toBe(2)
        ->and($answer['cursor'])->toBeGreaterThan($cursor);
});

test('nothing changed is an empty answer', function () {
    [$vendor, $home, , $cashier] = tccShop();
    tccProduct($vendor, $home);
    Sanctum::actingAs($cashier, ['pos']);

    $cursor = tccCursor($this, $vendor);
    $this->travel(5)->minutes();

    $answer = tccChanges($this, $vendor, $cursor);

    expect($answer['changed'])->toBe([])->and($answer['removed'])->toBe([])->and($answer['total'])->toBe(1);
});

test('a sale at this branch brings the new stock figure', function () {
    [$vendor, $home, , $cashier] = tccShop();
    $product = tccProduct($vendor, $home, 5);
    Sanctum::actingAs($cashier, ['pos']);

    $cursor = tccCursor($this, $vendor);
    $this->travel(5)->minutes();
    ProductStoreStock::where('product_id', $product->id)->where('store_id', $home->id)->first()->update(['quantity' => 3]);

    $answer = tccChanges($this, $vendor, $cursor);

    expect($answer['changed'][0]['id'])->toBe($product->id)
        ->and($answer['changed'][0]['available_stock'])->toEqual(3);
});

test('sold out, unpublished, hidden from the till or moved away: told to drop it', function (string $how) {
    [$vendor, $home, $other, $cashier] = tccShop();
    $product = tccProduct($vendor, $home, 5);
    tccProduct($vendor, $home, 5);
    Sanctum::actingAs($cashier, ['pos']);

    $cursor = tccCursor($this, $vendor);
    $this->travel(5)->minutes();

    match ($how) {
        'sold out' => ProductStoreStock::where('product_id', $product->id)->where('store_id', $home->id)->first()->update(['quantity' => 0]),
        'unpublished' => $product->update(['status' => 'draft']),
        'hidden' => $product->update(['show_in_pos' => false]),
        'moved' => $product->update(['store_id' => $other->id]),
    };

    $answer = tccChanges($this, $vendor, $cursor);

    expect($answer['removed'])->toBe([$product->id])
        ->and($answer['changed'])->toBe([])
        ->and($answer['total'])->toBe(1);
})->with(['sold out', 'unpublished', 'hidden', 'moved']);

test('another branch\'s product is never sent to this till', function () {
    [$vendor, $home, $other, $cashier] = tccShop();
    $there = tccProduct($vendor, $other, 5);
    tccProduct($vendor, $home, 5);
    Sanctum::actingAs($cashier, ['pos']);

    $cursor = tccCursor($this, $vendor);
    $this->travel(5)->minutes();
    ProductStoreStock::where('product_id', $there->id)->where('store_id', $other->id)->first()->update(['quantity' => 2]);

    $answer = tccChanges($this, $vendor, $cursor);

    // Its stock change touches the product row, so it may be listed to drop —
    // harmless, the till never held it. It must never arrive as a product.
    expect($answer['changed'])->toBe([])
        ->and(array_diff($answer['removed'], [$there->id]))->toBe([])
        ->and($answer['total'])->toBe(1);
});

test('a cursor older than a day is told to download in full', function () {
    [$vendor, $home, , $cashier] = tccShop();
    tccProduct($vendor, $home);
    Sanctum::actingAs($cashier, ['pos']);

    $answer = tccChanges($this, $vendor, now()->subDays(2)->timestamp);

    expect($answer['full'])->toBeTrue()->and($answer)->not->toHaveKey('changed');
});

test('another shop\'s till cannot ask, and nobody signed out can', function () {
    [$vendor, $home] = tccShop();
    tccProduct($vendor, $home);
    [, , , $stranger] = tccShop();

    $this->getJson("/api/pos/products/changes?vendor_id={$vendor->id}")->assertUnauthorized();

    Sanctum::actingAs($stranger, ['pos']);
    $this->getJson("/api/pos/products/changes?vendor_id={$vendor->id}")->assertForbidden();
});
