<?php

use App\Actions\Pickings\RecordPickingPaymentAction;
use App\Actions\Pickings\ReleaseToPickerAction;
use App\Models\InventoryLedger;
use App\Models\PosSaleItem;
use App\Models\ProductStoreStock;
use App\Models\ProductUnit;
use App\Models\StockCostLayer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;

uses(RefreshDatabase::class);

require_once __DIR__.'/../Reporting/ProfitTestHelpers.php';

// stock:fix-pack-costs — a pack price saved as the cost of one piece, and the
// sales costed from it. The shop: a piece sells for ₦900, a crate of 12 for
// ₦10,000 and really costs ₦9,000 (₦750 a piece). The mistake: a delivery
// saved at ₦9,000 a PIECE, so one crate sold books 12 × ₦9,000 = ₦108,000.

afterEach(fn () => Carbon::setTestNow());

/** The shop's batches replaced by these, one second apart, oldest first. */
function batches(array $ctx, array $batches): array
{
    $storeId = ProductStoreStock::where('product_id', $ctx['product']->id)->value('store_id');
    StockCostLayer::where('product_id', $ctx['product']->id)->delete();

    $made = [];
    foreach ($batches as [$qty, $cost]) {
        Carbon::setTestNow(now()->addSecond());
        $made[] = StockCostLayer::create([
            'product_id' => $ctx['product']->id, 'store_id' => $storeId, 'unit_cost' => $cost,
            'quantity_received' => $qty, 'quantity_remaining' => $qty, 'received_at' => now(),
        ]);
    }
    Carbon::setTestNow(now()->addSecond());

    return $made;
}

function fixPackCosts(array $ctx, array $options = []): PendingCommand
{
    return test()->artisan('stock:fix-pack-costs', array_merge(['--vendor' => $ctx['vendor']->id], $options));
}

it('corrects a pack cost saved per piece and the crate sold from it', function () {
    $ctx = profitShop();
    [$bad] = batches($ctx, [[24, 9000]]);

    ringUp($ctx, $ctx['crate'], 1, 10000);
    $line = PosSaleItem::sole();
    expect((float) $line->line_cost)->toBe(108000.0);

    fixPackCosts($ctx, ['--apply' => true, '--force' => true])->assertSuccessful();

    $line->refresh();
    expect((float) $bad->fresh()->unit_cost)->toBe(750.0)
        ->and((float) $line->line_cost)->toBe(9000.0)
        ->and((float) $line->line_profit)->toBe(1000.0)
        ->and((float) $line->cost_total)->toBe(9000.0)
        ->and($line->cost_source)->toBe('batch')
        ->and((float) InventoryLedger::where('transaction_type', 'pos_sale')->sole()->cost_total)->toBe(9000.0);
});

it('changes nothing without --apply', function () {
    $ctx = profitShop();
    [$bad] = batches($ctx, [[24, 9000]]);
    ringUp($ctx, $ctx['crate'], 1, 10000);

    fixPackCosts($ctx)
        ->expectsOutputToContain('Plan only')
        ->expectsOutputToContain('₦9,000.00 → ₦750.00 (Crate of 12)')
        ->assertSuccessful();

    expect((float) $bad->fresh()->unit_cost)->toBe(9000.0)
        ->and((float) PosSaleItem::sole()->line_cost)->toBe(108000.0);
});

it('re-costs a sale that drew on a good batch and a bad one exactly, by replaying them', function () {
    $ctx = profitShop();
    [$good, $bad] = batches($ctx, [[6, 750], [24, 9000]]);

    // 6 from the good batch at ₦750 and 6 from the bad one at ₦9,000.
    ringUp($ctx, $ctx['crate'], 1, 10000);
    expect((float) PosSaleItem::sole()->line_cost)->toBe(58500.0);

    fixPackCosts($ctx, ['--apply' => true, '--force' => true])->assertSuccessful();

    expect((float) PosSaleItem::sole()->line_cost)->toBe(9000.0)
        ->and((float) $good->fresh()->unit_cost)->toBe(750.0)
        ->and((float) $bad->fresh()->unit_cost)->toBe(750.0);
});

it('leaves later sales from good batches alone', function () {
    $ctx = profitShop();
    batches($ctx, [[12, 9000], [24, 750]]);

    ringUp($ctx, $ctx['crate'], 1, 10000); // all from the bad batch
    Carbon::setTestNow(now()->addSecond());
    ringUp($ctx, $ctx['piece'], 2, 900);   // from the good one

    fixPackCosts($ctx, ['--apply' => true, '--force' => true])->assertSuccessful();

    [$crate, $pieces] = PosSaleItem::orderBy('id')->get()->all();
    expect((float) $crate->line_cost)->toBe(9000.0)
        ->and((float) $pieces->line_cost)->toBe(1500.0)
        ->and((float) $pieces->line_profit)->toBe(300.0);
});

it('corrects the product cost price when it is a pack price too', function () {
    $ctx = profitShop();
    DB::table('products')->where('id', $ctx['product']->id)->update(['cost_price' => 9000]);

    fixPackCosts($ctx, ['--apply' => true, '--force' => true])->assertSuccessful();

    expect((float) $ctx['product']->fresh()->cost_price)->toBe(750.0);
});

it('corrects a line costed from the product cost rather than a batch', function () {
    $ctx = profitShop();
    ringUp($ctx, $ctx['crate'], 1, 10000);
    $line = PosSaleItem::sole();
    DB::table('pos_sale_items')->where('id', $line->id)->update([
        'cost_source' => 'fallback', 'unit_cost' => 9000, 'line_cost' => 108000, 'line_profit' => -98000,
    ]);

    fixPackCosts($ctx, ['--apply' => true, '--force' => true])->assertSuccessful();

    $line->refresh();
    expect((float) $line->line_cost)->toBe(9000.0)
        ->and((float) $line->line_profit)->toBe(1000.0)
        ->and($line->cost_source)->toBe('fallback');
});

it('leaves a cost that is dear but not clearly a pack price for a person to check', function () {
    $ctx = profitShop();
    [$dear] = batches($ctx, [[24, 1200]]); // 1.3× the ₦900 piece price

    fixPackCosts($ctx, ['--apply' => true, '--force' => true])
        ->expectsOutputToContain('Check by hand')
        ->assertSuccessful();

    expect((float) $dear->fresh()->unit_cost)->toBe(1200.0);
});

it('uses a cost given by hand with --set, and leaves a batch with --skip', function () {
    $ctx = profitShop();
    [$one, $two] = batches($ctx, [[12, 9000], [12, 9600]]);

    fixPackCosts($ctx, ['--apply' => true, '--force' => true, '--set' => ["{$one->id}=760"], '--skip' => [$two->id]])
        ->assertSuccessful();

    expect((float) $one->fresh()->unit_cost)->toBe(760.0)
        ->and((float) $two->fresh()->unit_cost)->toBe(9600.0);
});

it('falls back to the pack rule per line when the history does not replay to the record', function () {
    $ctx = profitShop();
    batches($ctx, [[24, 9000]]);
    ringUp($ctx, $ctx['crate'], 1, 10000);

    // Something this replay cannot see changed the record.
    InventoryLedger::where('transaction_type', 'pos_sale')->update(['cost_total' => 100000]);

    fixPackCosts($ctx, ['--apply' => true, '--force' => true])
        ->expectsOutputToContain('did not match the record')
        ->assertSuccessful();

    expect((float) PosSaleItem::sole()->line_cost)->toBe(9000.0)
        ->and((float) InventoryLedger::where('transaction_type', 'pos_sale')->sole()->cost_total)->toBe(100000.0);
});

it('does nothing a second time', function () {
    $ctx = profitShop();
    batches($ctx, [[24, 9000]]);
    ringUp($ctx, $ctx['crate'], 1, 10000);

    fixPackCosts($ctx, ['--apply' => true, '--force' => true])->assertSuccessful();
    fixPackCosts($ctx, ['--apply' => true, '--force' => true])
        ->expectsOutputToContain('0 product(s) to look at')
        ->assertSuccessful();

    expect((float) PosSaleItem::sole()->line_cost)->toBe(9000.0);
});

it('follows a bad batch through a picker: the picking line and the sale it settled', function () {
    require_once __DIR__.'/../Pickings/Helpers.php';

    $vendor = pickingVendor();
    $store = $vendor->defaultStore;
    $picker = pickingPicker($vendor);

    // Stocked while the cost price held a carton's ₦9,000, so the batch did too.
    $product = pickingProduct($vendor, $store, 24, cost: 9000, price: 1000);
    ProductUnit::create([
        'product_id' => $product->id, 'name' => 'Carton', 'conversion_factor' => 12,
        'price' => 11000, 'is_base' => false, 'is_active' => true,
    ]);

    Carbon::setTestNow(now()->addSecond());
    $picking = app(ReleaseToPickerAction::class)
        ->execute($picker, $store, [['product_id' => $product->id, 'quantity' => 2]]);
    $item = $picking->items->first();
    expect((float) $item->unit_cost)->toBe(9000.0);

    Carbon::setTestNow(now()->addSecond());
    app(RecordPickingPaymentAction::class)->execute(
        picker: $picker, store: $store, amount: 2000, itemIds: [$item->id], userId: $vendor->user_id,
    );
    $line = PosSaleItem::sole();
    expect((float) $line->line_cost)->toBe(18000.0);

    test()->artisan('stock:fix-pack-costs', ['--vendor' => $vendor->id, '--apply' => true, '--force' => true])
        ->assertSuccessful();

    $line->refresh();
    expect((float) $item->fresh()->unit_cost)->toBe(750.0)
        ->and((float) $line->line_cost)->toBe(1500.0)
        ->and((float) $line->line_profit)->toBe(500.0)
        ->and((float) $product->fresh()->cost_price)->toBe(750.0)
        ->and((float) StockCostLayer::where('product_id', $product->id)->sole()->unit_cost)->toBe(750.0);
});

it('leaves a line alone when it holds the same cost as a skipped batch, so a later --set can still fix both', function () {
    $ctx = profitShop();
    [$bad] = batches($ctx, [[24, 9000]]);
    ringUp($ctx, $ctx['crate'], 1, 10000);
    $line = PosSaleItem::sole();
    DB::table('pos_sale_items')->where('id', $line->id)->update(['cost_source' => 'fallback']);
    DB::table('products')->where('id', $ctx['product']->id)->update(['cost_price' => 9000]);

    fixPackCosts($ctx, ['--apply' => true, '--force' => true, '--skip' => [$bad->id]])->assertSuccessful();

    expect((float) $line->fresh()->line_cost)->toBe(108000.0)
        ->and((float) $ctx['product']->fresh()->cost_price)->toBe(9000.0);

    fixPackCosts($ctx, ['--apply' => true, '--force' => true, '--set' => ["{$bad->id}=700"]])->assertSuccessful();

    expect((float) $bad->fresh()->unit_cost)->toBe(700.0)
        ->and((float) $line->fresh()->line_cost)->toBe(8400.0)
        ->and((float) $ctx['product']->fresh()->cost_price)->toBe(700.0);
});

it('with --use-cost-price, gives a batch the owner already corrected on the product that cost', function () {
    $ctx = profitShop();
    [$dear] = batches($ctx, [[24, 1500]]); // 1.7×: no pack guess, left to check by hand
    ringUp($ctx, $ctx['piece'], 2, 900);
    expect((float) PosSaleItem::sole()->line_cost)->toBe(3000.0);

    fixPackCosts($ctx, ['--apply' => true, '--force' => true])->assertSuccessful();
    expect((float) $dear->fresh()->unit_cost)->toBe(1500.0);

    // The product says ₦750 a piece.
    fixPackCosts($ctx, ['--apply' => true, '--force' => true, '--use-cost-price' => true])->assertSuccessful();

    $line = PosSaleItem::sole();
    expect((float) $dear->fresh()->unit_cost)->toBe(750.0)
        ->and((float) $line->line_cost)->toBe(1500.0)
        ->and((float) $line->line_profit)->toBe(300.0);
});

it('with --use-cost-price, leaves a batch alone when the product cost is still too high itself', function () {
    $ctx = profitShop();
    [$dear] = batches($ctx, [[24, 1500]]);
    DB::table('products')->where('id', $ctx['product']->id)->update(['cost_price' => 1500]);

    fixPackCosts($ctx, ['--apply' => true, '--force' => true, '--use-cost-price' => true])->assertSuccessful();

    expect((float) $dear->fresh()->unit_cost)->toBe(1500.0);
});
