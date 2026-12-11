<?php

use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Products\AdminProductCatalogue;
use Database\Seeders\CatalogueEditorRoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

// The admin All Products list keeps every vendor's products in the browser
// (AdminProductCatalogue). These pin who may fetch it, what it carries, and
// that it notices changes.

beforeEach(function () {
    Storage::fake('public');
    setPermissionsTeamId(null);
});

function apcUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']));

    return $user;
}

function apcProduct(array $overrides = [], ?Vendor $vendor = null): Product
{
    $vendor ??= Vendor::create(['user_id' => User::factory()->create()->id, 'name' => 'Shop '.uniqid(), 'online_sales_enabled' => true]);

    return Product::create(array_merge([
        'vendor_id'      => $vendor->id,
        'category_id'    => Category::firstOrCreate(['name' => 'Phones'])->id,
        'name'           => 'Product '.uniqid(),
        'price'          => 1000,
        'cost_price'     => 55555.55,
        'stock_quantity' => 1,
        'status'         => 'published',
    ], $overrides));
}

function apcRows(array $data): array
{
    return collect($data['rows'])->mapWithKeys(fn (array $row) => [$row[0] => array_combine($data['columns'], $row)])->all();
}

test('only people who may view the catalogue can fetch it', function () {
    apcProduct();

    $this->getJson(route('admin.products.catalogue'))->assertUnauthorized();

    $this->actingAs(User::factory()->create())->getJson(route('admin.products.catalogue'))->assertForbidden();

    $this->actingAs(apcUser(CatalogueEditorRoleSeeder::ROLE))->getJson(route('admin.products.catalogue'))->assertOk();
});

test('the commission and discount overrides go to a super-admin only, cost to no one', function () {
    $product = apcProduct(['commission_rate' => 7.5, 'reseller_discount' => 2]);

    $editor = $this->actingAs(apcUser(CatalogueEditorRoleSeeder::ROLE))->getJson(route('admin.products.catalogue'))->assertOk();
    expect(apcRows($editor->json())[$product->id])->toMatchArray(['commission' => null, 'discount' => null])
        ->and($editor->getContent())->not->toContain('55555');

    $admin = $this->actingAs(apcUser('super_admin'))->getJson(route('admin.products.catalogue'))->assertOk();
    expect(apcRows($admin->json())[$product->id])->toMatchArray(['commission' => 7.5, 'discount' => 2])
        ->and($admin->getContent())->not->toContain('55555');
});

test('"online" agrees with what the storefront shows', function () {
    $shopOff = Vendor::create(['user_id' => User::factory()->create()->id, 'name' => 'Offline shop', 'online_sales_enabled' => false]);
    $cases = [
        'live'     => apcProduct(),
        'draft'    => apcProduct(['status' => 'draft']),
        'hidden'   => apcProduct(['show_online' => false]),
        'shop off' => apcProduct([], $shopOff),
        'no photo' => apcProduct(),
    ];
    foreach (['live', 'draft', 'hidden', 'shop off'] as $key) {
        $cases[$key]->addMedia(UploadedFile::fake()->image('p.jpg', 20, 20))->toMediaCollection('product-images');
    }

    $rows = apcRows(app(AdminProductCatalogue::class)->build(false));
    $visible = Product::query()->visibleOnline()->pluck('products.id')->all();

    foreach ($cases as $label => $product) {
        expect($rows[$product->id]['online'])->toBe(in_array($product->id, $visible), $label);
    }
    expect($rows[$cases['live']->id]['online'])->toBeTrue()
        ->and($rows[$cases['hidden']->id]['show_online'])->toBeFalse();
});

test('the version changes when a photo or a name changes, and an unchanged list answers "same"', function () {
    $this->actingAs(apcUser(CatalogueEditorRoleSeeder::ROLE));
    $product = apcProduct();
    $catalogue = app(AdminProductCatalogue::class);

    $v1 = $catalogue->version();
    $this->getJson(route('admin.products.catalogue', ['v' => $v1]))->assertExactJson(['same' => true, 'v' => $v1]);

    $this->travel(2)->seconds();
    $product->addMedia(UploadedFile::fake()->image('p.jpg', 20, 20))->toMediaCollection('product-images');
    $v2 = $catalogue->version();
    expect($v2)->not->toBe($v1);

    $this->travel(2)->seconds();
    $product->update(['online_name' => 'A better name']);
    expect($catalogue->version())->not->toBe($v2);

    $fresh = $this->getJson(route('admin.products.catalogue', ['v' => $v1]))->assertOk()->json();
    expect(apcRows($fresh)[$product->id])->toMatchArray(['online_name' => 'A better name', 'photos' => 1]);
});

test('the first page comes with the page, vendor A–Z then name, with its photos', function () {
    $zed = Vendor::create(['user_id' => User::factory()->create()->id, 'name' => 'Zed Stores', 'online_sales_enabled' => true]);
    $abc = Vendor::create(['user_id' => User::factory()->create()->id, 'name' => 'Abc Stores', 'online_sales_enabled' => true]);
    $z = apcProduct(['name' => 'Apple'], $zed);
    $b = apcProduct(['name' => 'Banana'], $abc);
    $a = apcProduct(['name' => 'Avocado'], $abc);
    $a->addMedia(UploadedFile::fake()->image('p.jpg', 20, 20))->toMediaCollection('product-images');

    $this->actingAs(apcUser(CatalogueEditorRoleSeeder::ROLE));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $config = Livewire::test(ListProducts::class)->instance()->getListConfig();
    $rows = collect($config['initial']['rows'])->map(fn ($r) => array_combine($config['columns'], $r));

    expect($rows->pluck('id')->all())->toBe([$a->id, $b->id, $z->id])
        ->and($rows->first()['photos'])->toBe(1)
        ->and($config['initial']['total'])->toBe(3)
        ->and($config['can'])->toBe(['photos' => true, 'onlineName' => true, 'commission' => false]);
});

test('saving a photo from a row tells the list to refresh', function () {
    $this->actingAs(apcUser(CatalogueEditorRoleSeeder::ROLE));
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $product = apcProduct();

    // What the row's "Photos" button sends: the table action, by product id.
    Livewire::test(ListProducts::class)
        ->call('mountAction', 'manageImages', [], ['table' => true, 'recordKey' => (string) $product->id])
        ->setTableActionData(['images' => [UploadedFile::fake()->image('new.jpg', 60, 60)]])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertDispatched('products-changed');

    expect($product->fresh()->getMedia('product-images'))->toHaveCount(1);
});
