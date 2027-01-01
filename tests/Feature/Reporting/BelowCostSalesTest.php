<?php

use App\Filament\Vendor\Widgets\StoreMetricsOverview;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\StockCostLayer;
use App\Services\Messaging\DailySummaryNotifier;
use App\Services\Reporting\BelowCostSales;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

require_once __DIR__.'/ProfitTestHelpers.php';

// The owner hears the same day when something sold below cost: a card on the
// dashboard and a line in the daily WhatsApp summary.

/** A crate of 12 at ₦10,000 when its pieces cost ₦900 each (₦10,800). */
function belowCostShop(): array
{
    $ctx = profitShop();
    StockCostLayer::where('product_id', $ctx['product']->id)->update(['unit_cost' => 900]);

    return $ctx;
}

it('counts the lines sold below cost and what they lost, worst first', function () {
    $ctx = belowCostShop();
    ringUp($ctx, $ctx['crate'], 1, 10000);   // −₦800
    ringUp($ctx, $ctx['piece'], 1, 1000);    // +₦100, not counted

    $found = BelowCostSales::between($ctx['vendor']->id, now()->subDay(), now()->addDay());

    expect($found['lines'])->toBe(1)
        ->and($found['loss'])->toBe(800.0)
        ->and($found['products'][0])->toMatchArray(['name' => 'Malt Drink', 'unit' => 'Crate', 'lines' => 1, 'loss' => 800.0]);
});

it('leaves out voided sales and lines with no cost', function () {
    $ctx = belowCostShop();
    $sale = ringUp($ctx, $ctx['crate'], 1, 10000);
    voidSaleInTest(PosSale::findOrFail($sale['id'] ?? $sale['sale']['id']));

    ringUp($ctx, $ctx['crate'], 1, 10000);
    PosSaleItem::latest('id')->first()->update(['line_cost' => null, 'line_profit' => null]);

    expect(BelowCostSales::between($ctx['vendor']->id, now()->subDay(), now()->addDay())['lines'])->toBe(0);
});

it('adds a below-cost line to the daily summary under net profit', function () {
    $note = (new ReflectionMethod(DailySummaryNotifier::class, 'belowCostNote'))
        ->invoke(app(DailySummaryNotifier::class), [
            'lines' => 2, 'loss' => 6200.0,
            'products' => [['name' => '30g Cadbury Hot Choco', 'unit' => 'roll', 'lines' => 2, 'loss' => 6200.0]],
        ]);

    expect($note)->toContain('2 sale lines below cost, losing ₦6,200.00')
        ->and($note)->toContain('30g Cadbury Hot Choco (roll)')
        ->and($note)->not->toContain('and others');

    expect((new ReflectionMethod(DailySummaryNotifier::class, 'belowCostNote'))
        ->invoke(app(DailySummaryNotifier::class), ['lines' => 0, 'loss' => 0.0, 'products' => []]))->toBe('');
});

it('shows a "Sold below cost" card on the dashboard only when something did', function () {
    $ctx = belowCostShop();
    test()->actingAs($ctx['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($ctx['vendor']);

    Livewire::test(StoreMetricsOverview::class, ['pageFilters' => ['preset' => 'today']])
        ->assertDontSee('Sold below cost');

    ringUp($ctx, $ctx['crate'], 1, 10000);
    test()->actingAs($ctx['owner']);

    Livewire::test(StoreMetricsOverview::class, ['pageFilters' => ['preset' => 'today']])
        ->assertSee('Sold below cost')
        ->assertSee('800.00');
});
