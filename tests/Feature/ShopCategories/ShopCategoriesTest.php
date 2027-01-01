<?php

use App\Filament\Vendor\Resources\Categories\CategoryResource;
use App\Filament\Vendor\Resources\Categories\Pages\ManageCategories;
use App\Filament\Vendor\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Categories\ShopCategories;
use App\Services\Products\QuickProductForm;
use App\Services\Purchases\PurchaseCatalogue;
use App\Services\VendorRoles;
use Database\Seeders\VendorPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

// Each shop sees and uses only its own categories; the website keeps browsing by
// the shared market list through products.market_category_id.

uses(RefreshDatabase::class);

function scShop(string $name = 'Shop'): array
{
    (new VendorPermissionsSeeder)->run();

    $owner = User::factory()->create();
    $vendor = Vendor::create(['user_id' => $owner->id, 'name' => $name.' '.uniqid()]);
    VendorRoles::seedFor($vendor);

    return compact('owner', 'vendor');
}

function shopCatPanelAs(User $user, Vendor $vendor): void
{
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($vendor);
}

function scProduct(Vendor $vendor, Category $category, array $over = []): Product
{
    return Product::create(array_merge([
        'vendor_id' => $vendor->id, 'category_id' => $category->id,
        'name' => 'Item '.uniqid(), 'price' => 1000, 'stock_quantity' => 5, 'status' => 'published',
    ], $over));
}

test('the shop picker lists only that shop\'s categories, sub-categories under their parent', function () {
    $a = scShop('A')['vendor'];
    $b = scShop('B')['vendor'];
    $food = Category::create(['name' => 'Food', 'vendor_id' => $a->id]);
    Category::create(['name' => 'Rice', 'vendor_id' => $a->id, 'parent_id' => $food->id]);
    Category::create(['name' => 'Phones', 'vendor_id' => $b->id]);
    Category::create(['name' => 'Market only']);

    expect(array_values(app(ShopCategories::class)->options($a->id)))->toBe(['Food', 'Food › Rice']);
});

test('the quick form offers only the shop\'s categories and refuses another shop\'s', function () {
    ['owner' => $owner, 'vendor' => $a] = scShop('A');
    $b = scShop('B')['vendor'];
    $mine = Category::create(['name' => 'Drinks', 'vendor_id' => $a->id]);
    $theirs = Category::create(['name' => 'Phones', 'vendor_id' => $b->id]);
    shopCatPanelAs($owner, $a);

    $form = app(QuickProductForm::class);

    expect(collect($form->options($a)['categories'])->pluck('name')->all())->toBe(['Drinks']);

    $input = [
        'name' => 'Stolen', 'sku' => '', 'category_id' => (string) $theirs->id,
        'store_id' => (string) Store::where('vendor_id', $a->id)->value('id'),
        'cost_price' => '100', 'price' => '200', 'status' => 'published', 'base_unit' => 'Piece',
        'default_unit_choice' => 'base', 'extraUnits' => [], 'barcode' => '', 'extraBaseBarcodes' => [],
        'photos' => [], 'tags' => [], 'new_tags' => [], 'specifications' => [], 'low_stock_threshold' => '5',
        'show_in_pos' => true, 'show_online' => true,
    ];

    expect(fn () => $form->save($a, null, $input))->toThrow(ValidationException::class);

    $saved = $form->save($a, null, [...$input, 'name' => 'Fine', 'category_id' => (string) $mine->id]);
    expect($saved->category_id)->toBe($mine->id);
});

test('bulk "move to category" refuses a category the shop does not own', function () {
    ['owner' => $owner, 'vendor' => $a] = scShop('A');
    $b = scShop('B')['vendor'];
    $mine = Category::create(['name' => 'Drinks', 'vendor_id' => $a->id]);
    $theirs = Category::create(['name' => 'Phones', 'vendor_id' => $b->id]);
    $p = scProduct($a, $mine);
    shopCatPanelAs($owner, $a);

    $page = Livewire::test(ListProducts::class)->instance();

    expect($page->bulkUpdate([$p->id], 'category_id', $theirs->id))->toMatchArray(['ok' => false])
        ->and($p->fresh()->category_id)->toBe($mine->id);
});

test('import makes categories in the shop and reuses them by name, never another shop\'s', function () {
    $a = scShop('A')['vendor'];
    $b = scShop('B')['vendor'];
    $theirs = Category::create(['name' => 'Chargers', 'vendor_id' => $b->id]);

    $id1 = app(ShopCategories::class)->named('chargers', $a->id);
    $id2 = app(ShopCategories::class)->named('CHARGERS', $a->id);

    expect($id1)->toBe($id2)->not->toBe($theirs->id)
        ->and(Category::find($id1)->vendor_id)->toBe($a->id);
});

test('a shop category named like a market one is linked to it for the website', function () {
    $drinks = Category::create(['name' => 'Drinks']);
    $a = scShop('A')['vendor'];

    $id = app(ShopCategories::class)->named('drinks', $a->id);

    expect(Category::find($id)->market_category_id)->toBe($drinks->id);
});

test('a product added from purchases lands in the shop\'s own Uncategorised', function () {
    $a = scShop('A')['vendor'];
    $b = scShop('B')['vendor'];
    $store = Store::where('vendor_id', $a->id)->first();

    $p = app(PurchaseCatalogue::class)->quickCreate($a, $store, ['name' => 'New thing', 'price' => 500]);
    $q = app(PurchaseCatalogue::class)->quickCreate($b, Store::where('vendor_id', $b->id)->first(), ['name' => 'Other', 'price' => 500]);

    expect($p->category->name)->toBe('Uncategorised')
        ->and($p->category->vendor_id)->toBe($a->id)
        ->and($q->category->vendor_id)->toBe($b->id);
});

test('the website browses by the shared category, whatever each shop calls it', function () {
    $drinks = Category::create(['name' => 'Drinks']);
    $soft = Category::create(['name' => 'Soft drinks', 'parent_id' => $drinks->id]);
    $a = scShop('A')['vendor'];
    $b = scShop('B')['vendor'];
    $pa = scProduct($a, Category::create(['name' => 'Cold stuff', 'vendor_id' => $a->id, 'market_category_id' => $soft->id]));
    $pb = scProduct($b, Category::create(['name' => 'Beverages', 'vendor_id' => $b->id, 'market_category_id' => $soft->id]));

    expect($pa->market_category_id)->toBe($soft->id)
        ->and($soft->marketProducts()->pluck('id')->all())->toBe([$pa->id, $pb->id]);
});

test('a new shop category is placed on the website by its name, or where its parent goes', function () {
    $phones = Category::create(['name' => 'Phones']);
    $a = scShop('A')['vendor'];

    $mine = Category::create(['name' => 'phones', 'vendor_id' => $a->id]);
    $under = Category::create(['name' => 'Tecno shelf', 'vendor_id' => $a->id, 'parent_id' => $mine->id]);
    $own = Category::create(['name' => 'Odds and ends', 'vendor_id' => $a->id]);

    expect($mine->market_category_id)->toBe($phones->id)
        ->and($under->market_category_id)->toBe($phones->id)
        ->and($own->market_category_id)->toBeNull();
});

test('the shop can choose where shoppers find a category, and its products move there', function () {
    ['owner' => $owner, 'vendor' => $a] = scShop('A');
    $phones = Category::create(['name' => 'Phones']);
    $audio = Category::create(['name' => 'Audio']);
    $mine = Category::create(['name' => 'Ear things', 'vendor_id' => $a->id, 'market_category_id' => $phones->id]);
    $p = scProduct($a, $mine);
    shopCatPanelAs($owner, $a);

    Livewire::test(ManageCategories::class)
        ->callTableAction('edit', $mine, ['market_category_id' => $audio->id])
        ->assertHasNoTableActionErrors();

    expect($p->fresh()->market_category_id)->toBe($audio->id)
        ->and($p->fresh()->category_id)->toBe($mine->id);
});

test('the Categories screen shows only this shop\'s categories', function () {
    ['owner' => $owner, 'vendor' => $a] = scShop('A');
    $b = scShop('B')['vendor'];
    $mine = Category::create(['name' => 'Drinks', 'vendor_id' => $a->id]);
    $theirs = Category::create(['name' => 'Phones', 'vendor_id' => $b->id]);
    $market = Category::create(['name' => 'Market thing']);
    shopCatPanelAs($owner, $a);

    Livewire::test(ManageCategories::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$theirs, $market]);
});

test('a category is added to this shop from the Categories screen', function () {
    ['owner' => $owner, 'vendor' => $a] = scShop('A');
    shopCatPanelAs($owner, $a);

    Livewire::test(ManageCategories::class)
        ->callAction('create', ['name' => 'Snacks', 'sort' => 0, 'is_active' => true])
        ->assertHasNoActionErrors();

    expect(Category::forShop($a)->pluck('name')->all())->toBe(['Snacks']);
});

test('two shops may each have a category of the same name, but one shop not twice', function () {
    ['owner' => $owner, 'vendor' => $a] = scShop('A');
    $b = scShop('B')['vendor'];
    Category::create(['name' => 'Snacks', 'vendor_id' => $b->id]);
    shopCatPanelAs($owner, $a);

    Livewire::test(ManageCategories::class)
        ->callAction('create', ['name' => 'Snacks', 'sort' => 0, 'is_active' => true])
        ->assertHasNoActionErrors()
        ->callAction('create', ['name' => 'snacks', 'sort' => 0, 'is_active' => true])
        ->assertHasActionErrors(['name']);
});

test('deleting a category moves its products first', function () {
    ['owner' => $owner, 'vendor' => $a] = scShop('A');
    $old = Category::create(['name' => 'Old', 'vendor_id' => $a->id]);
    $new = Category::create(['name' => 'New', 'vendor_id' => $a->id]);
    $p = scProduct($a, $old);
    shopCatPanelAs($owner, $a);

    Livewire::test(ManageCategories::class)
        ->callTableAction('delete', $old, ['move_to' => $new->id])
        ->assertHasNoTableActionErrors();

    expect(Category::find($old->id))->toBeNull()
        ->and($p->fresh()->category_id)->toBe($new->id);
});

test('a storekeeper without product editing can look but not change', function () {
    ['vendor' => $a] = scShop('A');
    $keeper = User::factory()->create();
    $a->users()->attach($keeper->id);
    setPermissionsTeamId($a->id);
    $keeper->assignRole('storekeeper');
    shopCatPanelAs($keeper, $a);

    expect(CategoryResource::canCreate())->toBeFalse();
});
