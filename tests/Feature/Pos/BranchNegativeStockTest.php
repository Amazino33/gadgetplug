<?php

use App\Filament\Vendor\Resources\Stores\Pages\EditStore;
use App\Filament\Vendor\Resources\Stores\Pages\ListStores;
use App\Models\Category;
use App\Models\PosSale;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Inventory\NegativeStock;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// One branch sells below zero while another refuses. The branch setting sits
// between the product's own override and the shop's setting.

function branchNegContext(bool $shopAllows = false): array
{
    $owner = User::factory()->create();
    $vendor = Vendor::create([
        'user_id' => $owner->id,
        'name' => 'Two Branch Shop',
        'pos_min_margin_percent' => 0,
        'allow_negative_stock' => $shopAllows,
    ]);

    $main = $vendor->defaultStore;
    $annex = Store::create(['vendor_id' => $vendor->id, 'name' => 'Annex']);
    $annex->users()->attach($owner->id);
    $main->users()->syncWithoutDetaching([$owner->id]);

    $category = Category::create(['name' => 'Drinks']);
    $make = fn (string $name, Store $store) => Product::create([
        'vendor_id' => $vendor->id,
        'store_id' => $store->id,
        'category_id' => $category->id,
        'name' => $name,
        'price' => 500,
        'cost_price' => 400,
        'stock_quantity' => 0,
        'status' => 'published',
        'show_in_pos' => true,
    ]);

    return [
        'owner' => $owner,
        'vendor' => $vendor,
        'main' => $main,
        'annex' => $annex,
        'mainProduct' => $make('Malt', $main),
        'annexProduct' => $make('Zobo', $annex),
    ];
}

function branchNegSale(array $ctx, Product $product, Store $store)
{
    Sanctum::actingAs($ctx['owner']);

    return test()->postJson('/api/pos/sales', [
        'vendor_id' => $ctx['vendor']->id,
        'store_id' => $store->id,
        'items' => [[
            'product_id' => $product->id,
            'product_name' => $product->name,
            'unit_price' => 500,
            'quantity' => 2,
        ]],
        'payment_method' => 'cash',
        'amount_tendered' => 1000,
        'vat_rate' => 0,
    ]);
}

it('decides product first, then branch, then shop', function () {
    $ctx = branchNegContext(shopAllows: false);
    $product = $ctx['annexProduct'];

    // Nothing set anywhere but the shop: the shop decides.
    expect(NegativeStock::allowed($product, $ctx['vendor'], $ctx['annex']))->toBeFalse();

    // The branch says yes: it beats the shop.
    $ctx['annex']->update(['allow_negative_stock' => true]);
    expect(NegativeStock::allowed($product, $ctx['vendor'], $ctx['annex']->fresh()))->toBeTrue()
        // Passing the id works the same as the model.
        ->and(NegativeStock::allowed($product, $ctx['vendor'], $ctx['annex']->id))->toBeTrue()
        // Another branch with nothing set still follows the shop.
        ->and(NegativeStock::allowed($product, $ctx['vendor'], $ctx['main']))->toBeFalse()
        // No branch given: the old shop-wide answer.
        ->and(NegativeStock::allowed($product, $ctx['vendor']))->toBeFalse();

    // The product's own override beats the branch.
    $product->update(['negative_stock_override' => false]);
    expect(NegativeStock::allowed($product->fresh(), $ctx['vendor'], $ctx['annex']->fresh()))->toBeFalse();

    // And a branch set to block beats a shop that allows.
    $ctx['vendor']->update(['allow_negative_stock' => true]);
    $ctx['main']->update(['allow_negative_stock' => false]);
    expect(NegativeStock::allowed($ctx['mainProduct'], $ctx['vendor']->fresh(), $ctx['main']->fresh()))->toBeFalse();
});

it('sells below zero at the branch that allows it and refuses at the one that does not', function () {
    $ctx = branchNegContext(shopAllows: false);
    $ctx['annex']->update(['allow_negative_stock' => true]);

    branchNegSale($ctx, $ctx['annexProduct'], $ctx['annex'])->assertCreated();

    branchNegSale($ctx, $ctx['mainProduct'], $ctx['main'])
        ->assertStatus(422)
        ->assertJsonFragment(['message' => 'Insufficient stock for product: Malt']);

    expect($ctx['annexProduct']->fresh()->stock_quantity)->toBe(-2)
        ->and($ctx['mainProduct']->fresh()->stock_quantity)->toBe(0)
        ->and(PosSale::count())->toBe(1);
});

it('lets a branch refuse when the shop allows', function () {
    $ctx = branchNegContext(shopAllows: true);
    $ctx['main']->update(['allow_negative_stock' => false]);

    branchNegSale($ctx, $ctx['mainProduct'], $ctx['main'])->assertStatus(422);
    branchNegSale($ctx, $ctx['annexProduct'], $ctx['annex'])->assertCreated();
});

it('applies the branch setting to sales synced from an offline till', function () {
    $ctx = branchNegContext(shopAllows: false);
    $ctx['annex']->update(['allow_negative_stock' => true]);
    Sanctum::actingAs($ctx['owner']);

    $sale = fn (Product $product, Store $store) => [
        'offline_id' => (string) Str::uuid(),
        'store_id' => $store->id,
        'items' => [[
            'product_id' => $product->id,
            'product_name' => $product->name,
            'unit_price' => 500,
            'quantity' => 2,
            'total' => 1000,
        ]],
        'subtotal' => 1000,
        'vat_amount' => 0,
        'total' => 1000,
        'payment_method' => 'cash',
        'amount_tendered' => 1000,
        'change_given' => 0,
        'completed_at' => now()->toIso8601String(),
    ];

    $this->postJson('/api/pos/sync', [
        'vendor_id' => $ctx['vendor']->id,
        'sales' => [$sale($ctx['annexProduct'], $ctx['annex']), $sale($ctx['mainProduct'], $ctx['main'])],
    ])->assertOk();

    expect($ctx['annexProduct']->fresh()->stock_quantity)->toBe(-2)
        ->and($ctx['mainProduct']->fresh()->stock_quantity)->toBe(0);
});

it('keeps an empty product on the till only at the branch that sells below zero', function () {
    $ctx = branchNegContext(shopAllows: false);

    // A cashier who works at one branch only.
    $cashier = function (Store $store) use ($ctx): User {
        $user = User::factory()->create();
        $ctx['vendor']->users()->attach($user->id);
        $store->users()->attach($user->id);

        return $user;
    };
    $annexCashier = $cashier($ctx['annex']);

    Sanctum::actingAs($annexCashier);
    expect($this->getJson('/api/pos/products?vendor_id='.$ctx['vendor']->id)->assertOk()->json())->toBeEmpty();

    $ctx['annex']->update(['allow_negative_stock' => true]);

    $products = $this->getJson('/api/pos/products?vendor_id='.$ctx['vendor']->id)->assertOk()->json();
    expect($products)->toHaveCount(1)
        ->and($products[0]['name'])->toBe('Zobo')
        ->and($products[0]['allow_negative'])->toBeTrue();
});

it('saves the branch setting from the branch edit form, including back to the shop setting', function () {
    $ctx = branchNegContext();

    $this->actingAs($ctx['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($ctx['vendor']);

    Livewire::test(EditStore::class, ['record' => $ctx['annex']->getRouteKey()])
        ->assertFormSet(['allow_negative_stock' => null])
        ->fillForm(['allow_negative_stock' => '1'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($ctx['annex']->fresh()->allow_negative_stock)->toBeTrue();

    Livewire::test(EditStore::class, ['record' => $ctx['annex']->getRouteKey()])
        ->assertFormSet(['allow_negative_stock' => '1'])
        ->fillForm(['allow_negative_stock' => '0'])
        ->call('save');

    expect($ctx['annex']->fresh()->allow_negative_stock)->toBeFalse();

    Livewire::test(EditStore::class, ['record' => $ctx['annex']->getRouteKey()])
        ->fillForm(['allow_negative_stock' => null])
        ->call('save');

    expect($ctx['annex']->fresh()->allow_negative_stock)->toBeNull();

    Livewire::test(ListStores::class)->assertOk();
});
