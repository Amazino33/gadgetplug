<?php

use App\Filament\Vendor\Resources\Products\ProductResource;
use App\Livewire\Vendor\ProductHistoryFeed;
use App\Models\Category;
use App\Models\InventoryLedger;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductUnit;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Products\ProductHistory;
use App\Services\VendorRoles;
use Database\Seeders\VendorPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// The product page's History tab: stock in and out, corrections, edits,
// prices, barcodes and selling units, newest first.

function historyShop(string $name = 'History Store'): array
{
    $owner  = User::factory()->create(['name' => 'Ada Owner']);
    $vendor = Vendor::create(['user_id' => $owner->id, 'name' => $name]);
    VendorRoles::seedFor($vendor);

    test()->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($vendor);

    $product = Product::create([
        'vendor_id'      => $vendor->id,
        'category_id'    => Category::firstOrCreate(['name' => 'Groceries'])->id,
        'name'           => 'Sunola Sugar',
        'price'          => 100,
        'cost_price'     => 80,
        'stock_quantity' => 10,
        'status'         => 'published',
        'barcode'        => '6151100000017',
    ]);

    return [$owner, $vendor, $product];
}

function historyLedger(Product $product, string $type, int|float $qty, string $at, ?string $ref = null): InventoryLedger
{
    return InventoryLedger::create([
        'vendor_id'        => $product->vendor_id,
        'product_id'       => $product->id,
        'transaction_type' => $type,
        'quantity_change'  => $qty,
        'reference'        => $ref,
        'user_id'          => auth()->id(),
        'occurred_at'      => Carbon::parse($at),
    ]);
}

function historyTitles(Product $product, string $filter = 'all', bool $withCost = true): array
{
    return collect((new ProductHistory($product->fresh(), $withCost))->page($filter)['entries'])->pluck('title')->all();
}

beforeEach(fn () => (new VendorPermissionsSeeder())->run());

test('stock in, out and corrections show newest first, each under its own filter', function () {
    [, , $product] = historyShop();

    historyLedger($product, 'restock', 24, '2026-12-01 09:00', 'PUR-0001');
    historyLedger($product, 'pos_sale', -2, '2026-12-02 10:00', 'POS-C0AE24F0');
    historyLedger($product, 'count_adjustment', -1, '2026-12-03 11:00');

    $entries = (new ProductHistory($product, true))->page('all')['entries'];
    $stock = collect($entries)->whereNotNull('qty')->values();

    expect($stock->pluck('title')->all())->toBe(['Stock count correction', 'Sold at the till', 'Stock received'])
        ->and($stock->pluck('qty')->all())->toBe(['−1', '−2', '+24'])
        ->and($stock[1]['reference'])->toBe('POS-C0AE24F0')
        ->and($stock[1]['who'])->toBe('Ada Owner');

    expect(historyTitles($product, 'in'))->toBe(['Stock received'])
        ->and(historyTitles($product, 'out'))->toBe(['Sold at the till'])
        ->and(historyTitles($product, 'corrections'))->toBe(['Stock count correction']);
});

test('a name change shows old and new, and stock-only log lines are left out', function () {
    [, , $product] = historyShop();

    $product->update(['stock_quantity' => 7]);
    $product->update(['name' => 'Sunola Sachet Sugar']);

    $edits = collect((new ProductHistory($product->fresh(), true))->page('edits')['entries']);

    expect($edits->pluck('title')->all())->toContain('Name changed', 'Product created as "Sunola Sugar"')
        ->and($edits->firstWhere('title', 'Name changed')['changes'])->toBe([['Name', 'Sunola Sugar', 'Sunola Sachet Sugar']])
        ->and($edits)->toHaveCount(2);
});

test('price and cost changes show once, and cost is hidden from those who cannot see it', function () {
    [, , $product] = historyShop();

    $product->update(['price' => 120, 'cost_price' => 90]);

    $withCost = collect((new ProductHistory($product->fresh(), true))->page('edits')['entries'])
        ->reject(fn ($e) => str_starts_with($e['title'], 'Product created'));

    expect($withCost)->toHaveCount(1)
        ->and($withCost->first()['changes'])->toBe([['Selling price', '₦100.00', '₦120.00'], ['Cost price', '₦80.00', '₦90.00']]);

    $noCost = collect((new ProductHistory($product->fresh(), false))->page('edits')['entries']);
    $all = json_encode($noCost->all());

    expect($all)->not->toContain('Cost price')
        ->and($all)->not->toContain('₦80.00')
        ->and($noCost->firstWhere('title', 'Selling price changed')['changes'])->toBe([['Selling price', '₦100.00', '₦120.00']]);
});

test('barcodes added, changed and removed are on the history, the main barcode once', function () {
    [, , $product] = historyShop();

    $extra = ProductBarcode::create(['product_id' => $product->id, 'barcode' => '111222333']);
    $extra->update(['barcode' => '111222334']);
    $extra->delete();
    $product->update(['barcode' => '6151100000024']);

    $entries = collect((new ProductHistory($product->fresh(), true))->page('barcodes')['entries']);

    expect($entries->pluck('title')->all())->toBe(['Main barcode changed', 'Barcode removed', 'Barcode changed', 'Barcode added'])
        ->and($entries[0]['changes'])->toBe([['Main barcode', '6151100000017', '6151100000024']])
        ->and($entries[2]['changes'])->toBe([['Barcode', '111222333', '111222334']]);
});

test('removing a selling unit logs the unit and each of its barcodes', function () {
    [, , $product] = historyShop();

    $crate = ProductUnit::create(['product_id' => $product->id, 'name' => 'Crate', 'conversion_factor' => 24, 'price' => 2300, 'is_base' => false]);
    ProductBarcode::create(['product_id' => $product->id, 'product_unit_id' => $crate->id, 'barcode' => '999000']);

    $crate->delete();

    $entries = collect((new ProductHistory($product->fresh(), true))->page('barcodes')['entries']);

    expect($entries->pluck('title')->all())->toBe(['Selling unit removed', 'Barcode removed', 'Barcode added', 'Selling unit added'])
        ->and($entries[1]['details'])->toBe(['999000', 'for Crate'])
        ->and(ProductBarcode::where('barcode', '999000')->exists())->toBeFalse();
});

test('barcodes added before logging began still show, with the day they were added', function () {
    [, , $product] = historyShop();

    // As a row written before this change would be: no log line about it.
    ProductBarcode::withoutEvents(fn () => ProductBarcode::create([
        'vendor_id' => $product->vendor_id, 'product_id' => $product->id, 'barcode' => '5550001',
    ]));

    $entry = collect((new ProductHistory($product->fresh(), true))->page('barcodes')['entries'])
        ->firstWhere('title', 'Barcode added');

    expect($entry['details'])->toBe(['5550001']);
});

test('a long history comes a page at a time with nothing twice and nothing missed', function () {
    [, , $product] = historyShop();

    for ($i = 0; $i < 95; $i++) {
        historyLedger($product, 'pos_sale', -1, Carbon::parse('2026-11-01 08:00')->addMinutes($i)->toDateTimeString(), 'POS-' . $i);
    }

    $history = new ProductHistory($product, true);
    $seen = [];
    $before = null;

    do {
        $page = $history->page('out', $before);
        $seen = [...$seen, ...collect($page['entries'])->pluck('reference')->all()];
        $before = $page['next'];
    } while ($before !== null);

    expect($seen)->toHaveCount(95)
        ->and(array_unique($seen))->toHaveCount(95)
        ->and($seen[0])->toBe('POS-94');
});

test('the History tab opens on the product page for the shop and filters', function () {
    [, , $product] = historyShop();
    historyLedger($product, 'pos_sale', -2, '2026-12-02 10:00', 'POS-C0AE24F0');

    Livewire::test(ProductHistoryFeed::class, ['productId' => $product->id])
        ->assertSee('Sold at the till')
        ->assertSee('POS-C0AE24F0')
        ->call('setFilter', 'in')
        ->assertDontSee('POS-C0AE24F0');

    $url = ProductResource::getUrl('view', ['record' => $product->id], panel: 'vendor', tenant: Filament::getTenant());
    test()->get($url)->assertOk()->assertSee('History');
});

test('another shop\'s product history cannot be opened', function () {
    [, , $theirs] = historyShop('Other Store');
    historyShop();

    Livewire::test(ProductHistoryFeed::class, ['productId' => $theirs->id]);
})->throws(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
