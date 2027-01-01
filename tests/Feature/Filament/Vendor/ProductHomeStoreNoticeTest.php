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
// Staff now pick the branch when adding a product (from their own
// branches), so a Refresh on that branch's till shows it — no logout.
// Moving an existing product (and its stock) stays the owner's.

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

function homeStoreFields(array $ctx, string $name, array $extra = []): array
{
    return array_merge([
        'name' => $name,
        'category_id' => Category::create(['name' => 'Audio '.uniqid(), 'vendor_id' => $ctx['vendor']->id])->id,
        'price' => 2500,
    ], $extra);
}

test('staff with several branches pick the branch, starting from the one they are working in', function () {
    $ctx = homeStoreVendor();
    $manager = homeStoreManager($ctx, [$ctx['main'], $ctx['phones']]);
    homeStoreActAs($ctx, $manager, $ctx['main']);

    Livewire::test(CreateProduct::class)
        ->assertOk()
        ->assertSee('Home store')
        ->assertFormSet(['store_id' => $ctx['main']->id])
        ->assertDontSee('This product will be added to');
});

test('a product is homed in the branch staff picked, not the one they were working in', function () {
    $ctx = homeStoreVendor();
    $manager = homeStoreManager($ctx, [$ctx['main'], $ctx['phones']]);
    homeStoreActAs($ctx, $manager, $ctx['main']);

    Livewire::test(CreateProduct::class)
        ->fillForm(homeStoreFields($ctx, 'Picked Earphone', ['store_id' => $ctx['phones']->id]))
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Product::where('name', 'Picked Earphone')->value('store_id'))->toBe($ctx['phones']->id);
});

test('staff cannot home a product in a branch they are not assigned to', function () {
    $ctx = homeStoreVendor();
    $uyo = Store::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Uyo Branch']);
    $manager = homeStoreManager($ctx, [$ctx['main'], $ctx['phones']]);
    homeStoreActAs($ctx, $manager, $ctx['main']);

    Livewire::test(CreateProduct::class)
        ->assertDontSee('Uyo Branch')
        ->fillForm(homeStoreFields($ctx, 'Sneaky Earphone', ['store_id' => $uyo->id]))
        ->call('create')
        ->assertHasFormErrors(['store_id']);

    expect(Product::where('name', 'Sneaky Earphone')->exists())->toBeFalse();
});

test('staff with a single branch in a multi-branch shop are told where it goes', function () {
    $ctx = homeStoreVendor();
    $manager = homeStoreManager($ctx, [$ctx['phones']]);
    homeStoreActAs($ctx, $manager, $ctx['phones']);

    Livewire::test(CreateProduct::class)
        ->assertOk()
        ->assertSee('This product will be added to')
        ->assertSee('Phones Branch')
        ->assertDontSee('Home store');

    Livewire::test(CreateProduct::class)
        ->fillForm(homeStoreFields($ctx, 'Single Branch Earphone'))
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Product::where('name', 'Single Branch Earphone')->value('store_id'))->toBe($ctx['phones']->id);
});

test('the owner keeps the Home store picker with every branch', function () {
    $ctx = homeStoreVendor();
    homeStoreActAs($ctx, $ctx['owner']);

    Livewire::test(CreateProduct::class)
        ->assertOk()
        ->assertSee('Home store')
        ->assertSee('Phones Branch')
        ->assertDontSee('This product will be added to');
});

test('a shop with a single branch shows no branch choice or notice', function () {
    $ctx = homeStoreVendor(secondBranch: false);
    $manager = homeStoreManager($ctx, [$ctx['main']]);
    homeStoreActAs($ctx, $manager);

    Livewire::test(CreateProduct::class)
        ->assertOk()
        ->assertDontSee('Home store')
        ->assertDontSee('This product will be added to');
});

test('editing: staff see the product\'s branch but cannot move it', function () {
    $ctx = homeStoreVendor();
    $manager = homeStoreManager($ctx, [$ctx['main'], $ctx['phones']]);

    $product = Product::create([
        'vendor_id' => $ctx['vendor']->id,
        'store_id' => $ctx['phones']->id,
        'category_id' => Category::create(['name' => 'Audio '.uniqid(), 'vendor_id' => $ctx['vendor']->id])->id,
        'name' => 'Homed At Phones',
        'price' => 1000,
        'status' => 'published',
    ]);

    homeStoreActAs($ctx, $manager, $ctx['phones']);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->assertOk()
        ->assertSee('Phones Branch')
        ->assertDontSee('Home store')
        ->assertDontSee('This product will be added to');
});
