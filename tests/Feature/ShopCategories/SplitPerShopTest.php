<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

// Categories used to be one list shared by every shop. categories:split-per-shop
// gives each shop its own copy of the categories its products use; the shared
// rows stay as market categories for the website.

uses(RefreshDatabase::class);

function splitShop(string $name = 'Shop'): Vendor
{
    return Vendor::create(['user_id' => User::factory()->create()->id, 'name' => $name.' '.uniqid()]);
}

// A product as it was before the split: sitting straight on the shared
// category. Saving through the model would now swap in the shop's copy, so the
// old state is written underneath it.
function shopSplitProduct(Vendor $vendor, Category $category, array $overrides = []): Product
{
    $before = (int) DB::table('categories')->max('id');

    $product = Product::create(array_merge([
        'vendor_id' => $vendor->id, 'category_id' => $category->id,
        'name' => 'Item '.uniqid(), 'price' => 1000, 'stock_quantity' => 5, 'status' => 'published',
    ], $overrides));

    DB::table('products')->where('id', $product->id)->update([
        'category_id' => $category->id,
        'market_category_id' => $category->vendor_id === null ? $category->id : $category->market_category_id,
    ]);
    // The copy the swap just made is not part of the old state.
    DB::table('categories')->where('id', '>', $before)->where('vendor_id', $vendor->id)->orderByDesc('id')->get(['id'])
        ->each(fn ($c) => DB::table('categories')->where('id', $c->id)->delete());

    return $product->refresh();
}

test('each shop gets its own copy of the categories its products use, and nothing else', function () {
    $drinks = Category::create(['name' => 'Drinks']);
    $snacks = Category::create(['name' => 'Snacks']);
    $unused = Category::create(['name' => 'Phones']);

    $a = splitShop('A');
    $b = splitShop('B');
    $pa = shopSplitProduct($a, $drinks);
    $pb = shopSplitProduct($b, $drinks);
    $pb2 = shopSplitProduct($b, $snacks);

    $this->artisan('categories:split-per-shop', ['--force' => true])->assertSuccessful();

    expect(Category::forShop($a)->pluck('name')->all())->toBe(['Drinks'])
        ->and(Category::forShop($b)->orderBy('name')->pluck('name')->all())->toBe(['Drinks', 'Snacks']);

    $pa->refresh();
    $pb->refresh();

    // Two different rows, each owned by its shop.
    expect($pa->category->vendor_id)->toBe($a->id)
        ->and($pb->category->vendor_id)->toBe($b->id)
        ->and($pa->category_id)->not->toBe($pb->category_id)
        // The website still sees both under the shared Drinks.
        ->and($pa->market_category_id)->toBe($drinks->id)
        ->and($pb->market_category_id)->toBe($drinks->id)
        ->and($pa->category->market_category_id)->toBe($drinks->id);

    // The shared rows are untouched market categories.
    expect(Category::market()->pluck('id')->sort()->values()->all())->toBe([$drinks->id, $snacks->id, $unused->id]);
});

test('a sub-category is copied with its parent, so the shop keeps the same tree', function () {
    $food = Category::create(['name' => 'Food']);
    $rice = Category::create(['name' => 'Rice', 'parent_id' => $food->id]);
    $shop = splitShop();
    $p = shopSplitProduct($shop, $rice);

    $this->artisan('categories:split-per-shop', ['--force' => true])->assertSuccessful();

    $copy = $p->refresh()->category;

    expect($copy->vendor_id)->toBe($shop->id)
        ->and($copy->parent->vendor_id)->toBe($shop->id)
        ->and($copy->parent->name)->toBe('Food')
        ->and($copy->parent->market_category_id)->toBe($food->id);
});

test('archived products move too', function () {
    $cat = Category::create(['name' => 'Old stock']);
    $shop = splitShop();
    $p = shopSplitProduct($shop, $cat, ['status' => 'archived']);

    $this->artisan('categories:split-per-shop', ['--force' => true])->assertSuccessful();

    expect($p->refresh()->category->vendor_id)->toBe($shop->id);
});

test('without --force nothing is written', function () {
    $cat = Category::create(['name' => 'Drinks']);
    $shop = splitShop();
    $p = shopSplitProduct($shop, $cat);

    $this->artisan('categories:split-per-shop')->assertSuccessful();

    expect($p->refresh()->category_id)->toBe($cat->id)
        ->and(Category::forShop($shop)->count())->toBe(0);
});

test('a second run changes nothing', function () {
    $cat = Category::create(['name' => 'Drinks']);
    $shop = splitShop();
    shopSplitProduct($shop, $cat);

    $this->artisan('categories:split-per-shop', ['--force' => true])->assertSuccessful();
    $before = DB::table('categories')->count();
    $this->artisan('categories:split-per-shop', ['--force' => true])->assertSuccessful();

    expect(DB::table('categories')->count())->toBe($before);
});

test('a product added on a shared category after the split joins the existing copy', function () {
    $cat = Category::create(['name' => 'Drinks']);
    $shop = splitShop();
    $first = shopSplitProduct($shop, $cat);

    $this->artisan('categories:split-per-shop', ['--force' => true])->assertSuccessful();
    $late = shopSplitProduct($shop, $cat);
    $this->artisan('categories:split-per-shop', ['--force' => true])->assertSuccessful();

    expect($late->refresh()->category_id)->toBe($first->refresh()->category_id)
        ->and(Category::forShop($shop)->count())->toBe(1);
});

test('one shop at a time with --vendor leaves the others alone', function () {
    $cat = Category::create(['name' => 'Drinks']);
    $a = splitShop('A');
    $b = splitShop('B');
    shopSplitProduct($a, $cat);
    $pb = shopSplitProduct($b, $cat);

    $this->artisan('categories:split-per-shop', ['--force' => true, '--vendor' => $a->id])->assertSuccessful();

    expect($pb->refresh()->category_id)->toBe($cat->id)
        ->and(Category::forShop($b)->count())->toBe(0);
});

test('--undo puts products back on the shared categories and removes empty copies', function () {
    $food = Category::create(['name' => 'Food']);
    $rice = Category::create(['name' => 'Rice', 'parent_id' => $food->id]);
    $shop = splitShop();
    $p = shopSplitProduct($shop, $rice);

    $this->artisan('categories:split-per-shop', ['--force' => true])->assertSuccessful();
    $this->artisan('categories:split-per-shop', ['--force' => true, '--undo' => true])->assertSuccessful();

    expect($p->refresh()->category_id)->toBe($rice->id)
        ->and(Category::forShop($shop)->count())->toBe(0);
});

test('a new product in a shop category gets the website category its copy came from', function () {
    $drinks = Category::create(['name' => 'Drinks']);
    $shop = splitShop();
    $copy = Category::create(['name' => 'Cold drinks', 'vendor_id' => $shop->id, 'market_category_id' => $drinks->id]);

    $p = shopSplitProduct($shop, $copy);

    expect($p->market_category_id)->toBe($drinks->id);
});

test('a category the shop made itself leaves the website category for the admin to set', function () {
    $shop = splitShop();
    $own = Category::create(['name' => 'Our specials', 'vendor_id' => $shop->id]);

    $p = shopSplitProduct($shop, $own);

    expect($p->market_category_id)->toBeNull();
});

test('a sub-category must sit under a category of the same shop', function () {
    $a = splitShop('A');
    $b = splitShop('B');
    $parent = Category::create(['name' => 'Food', 'vendor_id' => $a->id]);

    expect(fn () => Category::create(['name' => 'Rice', 'vendor_id' => $b->id, 'parent_id' => $parent->id]))
        ->toThrow(InvalidArgumentException::class, 'same shop');

    expect(fn () => Category::create(['name' => 'Rice', 'parent_id' => $parent->id]))
        ->toThrow(InvalidArgumentException::class, 'same shop');
});

test('a product handed a market category is put in the copy its shop owns', function () {
    $drinks = Category::create(['name' => 'Drinks']);
    $shop = splitShop();

    $p = Product::create([
        'vendor_id' => $shop->id, 'category_id' => $drinks->id,
        'name' => 'Coke', 'price' => 500, 'stock_quantity' => 1, 'status' => 'published',
    ]);

    expect($p->category->vendor_id)->toBe($shop->id)
        ->and($p->category->name)->toBe('Drinks')
        ->and($p->market_category_id)->toBe($drinks->id);
});

test('a product handed a category from another shop gets a copy its own shop owns', function () {
    $drinks = Category::create(['name' => 'Drinks']);
    $a = splitShop('A');
    $b = splitShop('B');
    $aDrinks = Category::create(['name' => 'Drinks', 'vendor_id' => $a->id, 'market_category_id' => $drinks->id]);

    $p = Product::create([
        'vendor_id' => $b->id, 'category_id' => $aDrinks->id,
        'name' => 'Fanta', 'price' => 500, 'stock_quantity' => 1, 'status' => 'published',
    ]);

    expect($p->category->vendor_id)->toBe($b->id)
        ->and($p->market_category_id)->toBe($drinks->id)
        ->and(Category::forShop($a)->count())->toBe(1);
});
