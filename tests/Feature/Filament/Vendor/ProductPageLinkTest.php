<?php

use App\Filament\Vendor\Resources\Products\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Services\VendorRoles;
use Database\Seeders\VendorPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// The Products list and the Sales & Profit "Edit price" button build product
// links from the id. The product pages used to look products up by slug, so
// every one of those links ended on a 404.

function productLinkShop(string $name = 'Link Test Store'): array
{
    $owner  = User::factory()->create();
    $vendor = Vendor::create(['user_id' => $owner->id, 'name' => $name]);
    VendorRoles::seedFor($vendor);

    $product = Product::create([
        'vendor_id'      => $vendor->id,
        'category_id'    => Category::firstOrCreate(['name' => 'Link Category'])->id,
        'name'           => 'Sunola Sachet Sugar',
        'price'          => 100,
        'cost_price'     => 80,
        'stock_quantity' => 5,
        'status'         => 'published',
    ]);

    return [$owner, $vendor, $product];
}

beforeEach(fn () => (new VendorPermissionsSeeder())->run());

test('the product page and edit page open from the id the list uses', function () {
    [$owner, $vendor, $product] = productLinkShop();

    $view = str_replace('__ID__', (string) $product->id, ProductResource::getUrl('view', ['record' => '__ID__'], panel: 'vendor', tenant: $vendor));
    $edit = str_replace('__ID__', (string) $product->id, ProductResource::getUrl('edit', ['record' => '__ID__'], panel: 'vendor', tenant: $vendor));

    $this->actingAs($owner)->get($view)->assertOk()->assertSee('Sunola Sachet Sugar');
    $this->actingAs($owner)->get($edit)->assertOk();
});

// Links the server builds from the model itself still carry the slug.
test('a link with the slug still opens the product', function () {
    [$owner, $vendor, $product] = productLinkShop();

    $url = ProductResource::getUrl('view', ['record' => $product->slug], panel: 'vendor', tenant: $vendor);

    $this->actingAs($owner)->get($url)->assertOk()->assertSee('Sunola Sachet Sugar');
});

test('another shop\'s product id does not open', function () {
    [$owner, $vendor] = productLinkShop();
    [, , $theirs]     = productLinkShop('Other Store');

    $url = ProductResource::getUrl('view', ['record' => $theirs->id], panel: 'vendor', tenant: $vendor);

    $this->actingAs($owner)->get($url)->assertNotFound();
});
