<?php

use App\Filament\Vendor\Resources\Products\Pages\CreateProduct;
use App\Filament\Vendor\Resources\Products\Pages\EditProduct;
use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ActiveStore;
use App\Services\VendorRoles;
use Database\Seeders\VendorPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// Zeelink, 21/12/2026: staff added products while the panel was on the
// default branch without knowing it. The products were homed there, the
// Zeelink Phones till never showed them, and one was added three times.
// Only the owner sees the Home store picker; everyone else now sees where
// the product is going.

function homeStoreVendor(bool $secondBranch = true): array
{
    (new VendorPermissionsSeeder)->run();

    $owner = User::factory()->create();
    $vendor = Vendor::create(['user_id' => $owner->id, 'name' => 'Home Store Notice '.uniqid()]);
    VendorRoles::seedFor($vendor);

    $main = $vendor->defaultStore;
    $phones = $secondBranch ? Store::create(['vendor_id' => $vendor->id, 'name' => 'Phones Branch']) : null;

    return compact('owner', 'vendor', 'main', 'phones');
}

function homeStoreManager(array $ctx, array $stores): User
{
    $manager = User::factory()->create();
    $ctx['vendor']->users()->syncWithoutDetaching([$manager->id]);
    setPermissionsTeamId($ctx['vendor']->id);
    $manager->assignRole('product_manager');

    foreach ($stores as $store) {
        $manager->stores()->attach($store->id);
    }

    return $manager;
}

function homeStoreActAs(array $ctx, User $user, ?Store $working = null): void
{
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($ctx['vendor']);

    if ($working) {
        ActiveStore::set($ctx['vendor'], $user, $working);
    }
}

test('staff who cannot pick the branch are told which one a new product goes to', function () {
    $ctx = homeStoreVendor();
    $manager = homeStoreManager($ctx, [$ctx['main'], $ctx['phones']]);
    homeStoreActAs($ctx, $manager, $ctx['phones']);

    Livewire::test(CreateProduct::class)
        ->assertOk()
        ->assertSee('This product will be added to')
        ->assertSee('Phones Branch')
        ->assertDontSee('Home store');
});

test('the product is homed in the branch the notice named', function () {
    $ctx = homeStoreVendor();
    $manager = homeStoreManager($ctx, [$ctx['main'], $ctx['phones']]);
    homeStoreActAs($ctx, $manager, $ctx['phones']);

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Notice Earphone',
            'category_id' => Category::create(['name' => 'Audio '.uniqid()])->id,
            'price' => 2500,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Product::where('name', 'Notice Earphone')->value('store_id'))->toBe($ctx['phones']->id);
});

test('the owner keeps the Home store picker and gets no duplicate notice', function () {
    $ctx = homeStoreVendor();
    homeStoreActAs($ctx, $ctx['owner']);

    Livewire::test(CreateProduct::class)
        ->assertOk()
        ->assertSee('Home store')
        ->assertDontSee('This product will be added to');
});

test('a shop with a single branch shows no branch notice at all', function () {
    $ctx = homeStoreVendor(secondBranch: false);
    $manager = homeStoreManager($ctx, [$ctx['main']]);
    homeStoreActAs($ctx, $manager);

    Livewire::test(CreateProduct::class)
        ->assertOk()
        ->assertDontSee('This product will be added to');
});

test('editing shows the product\'s own branch, not the one being worked in', function () {
    $ctx = homeStoreVendor();
    $manager = homeStoreManager($ctx, [$ctx['main'], $ctx['phones']]);

    $product = Product::create([
        'vendor_id' => $ctx['vendor']->id,
        'store_id' => $ctx['phones']->id,
        'category_id' => Category::create(['name' => 'Audio '.uniqid()])->id,
        'name' => 'Homed At Phones',
        'price' => 1000,
        'status' => 'published',
    ]);

    homeStoreActAs($ctx, $manager, $ctx['phones']);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->assertOk()
        ->assertSee('Phones Branch')
        ->assertDontSee('This product will be added to');
});
