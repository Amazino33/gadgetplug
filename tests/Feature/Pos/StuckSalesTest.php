<?php

use App\Models\PosSale;
use App\Models\PosSyncRejection;
use App\Models\Store;
use App\Support\Pos\StuckReason;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/../StockTake/Helpers.php';

// What a till is told about a sale it could not get recorded, and what the
// owner's list of refused sales keeps about it.

function stuckSync(array $ctx, array $over = [], array $line = [])
{
    $product = $ctx['product'];

    return test()->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [[
        'offline_id' => 'stuck-'.uniqid(),
        'items' => [[
            'product_id' => $product->id, 'product_name' => $product->name,
            'unit_price' => $product->price, 'quantity' => 1, 'total' => $product->price, ...$line,
        ]],
        'payment_method' => 'cash',
        'total' => $line['total'] ?? $product->price,
        'completed_at' => now()->toIso8601String(),
        'store_id' => $ctx['store']->id,
        ...$over,
    ]]])->assertOk()->json('results.0');
}

function stuckContext(int $onShelf = 50): array
{
    $ctx = stockTakeContext();
    $ctx['product'] = stProduct($ctx, 'Peak Milk 400g', $onShelf);
    Sanctum::actingAs($ctx['owner'], ['pos']);

    return $ctx;
}

test('a sale for more than the shelf holds says which kind of refusal it is', function () {
    expect(stuckSync(stuckContext(1), line: ['quantity' => 5, 'total' => 1_000_000]))
        ->toMatchArray(['status' => 'error', 'code' => StuckReason::STOCK])
        ->and(PosSale::count())->toBe(0);
});

test('a price below the floor is told apart from other refusals', function () {
    $ctx = stuckContext();
    $ctx['product']->update(['cost_price' => 100, 'price' => 200, 'allow_pos_price_override' => true]);
    $ctx['vendor']->update(['pos_allow_price_change' => true]);

    expect(stuckSync($ctx, line: ['unit_price' => 10, 'total' => 10]))
        ->toMatchArray(['status' => 'rejected', 'code' => StuckReason::PRICE]);
});

test('another cashier\'s sale and another branch\'s sale each say so', function () {
    $ctx = stuckContext();

    expect(stuckSync($ctx, ['cashier_id' => $ctx['keeperA']->id])['code'])->toBe(StuckReason::CASHIER);

    $elsewhere = Store::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Ikeja']);
    Sanctum::actingAs($ctx['keeperA'], ['pos']);

    expect(stuckSync($ctx, ['store_id' => $elsewhere->id])['code'])->toBe(StuckReason::BRANCH);
});

test('a fault is called a server problem, and its technical message stays off the till', function () {
    $ctx = stuckContext();
    PosSale::creating(fn () => throw new RuntimeException('SQLSTATE[40001]: Deadlock found'));

    $result = stuckSync($ctx);

    expect($result)->toMatchArray(['status' => 'error', 'code' => StuckReason::SERVER])
        ->and($result['message'])->not->toContain('SQLSTATE');

    PosSale::flushEventListeners();
});

test('the owner\'s list keeps the kind of refusal and what puts it right', function () {
    stuckSync(stuckContext(1), line: ['quantity' => 5, 'total' => 1_000_000]);

    expect(PosSyncRejection::sole())
        ->code->toBe(StuckReason::STOCK)
        ->advice()->toContain('Correct this product')
        ->and((new PosSyncRejection)->advice())->toBeNull();
});

test('a sale rung again to correct a refused one clears it from the missing list', function () {
    $ctx = stuckContext(1);
    stuckSync($ctx, ['offline_id' => 'first'], ['quantity' => 5, 'total' => 1_000_000]);
    stuckSync($ctx, ['offline_id' => 'another'], ['quantity' => 5, 'total' => 1_000_000]);

    expect(stuckSync($ctx, ['offline_id' => 'second', 'replaces_offline_id' => 'first'])['status'])->toBe('synced')
        ->and(PosSyncRejection::outstanding()->pluck('offline_id')->all())->toBe(['another'])
        ->and(PosSyncRejection::where('offline_id', 'first')->value('pos_sale_id'))->toBe(PosSale::sole()->id);
});

test('the slower of two copies sent at once is told the sale is already in', function () {
    $ctx = stuckContext();
    $reference = 'POS-'.strtoupper(substr(md5('twice'), 0, 8));
    $raced = false;

    // The other copy saves between this one's check and its own save.
    PosSale::creating(function (PosSale $sale) use (&$raced, $reference) {
        if ($raced || $sale->reference !== $reference) {
            return;
        }

        $raced = true;
        $copy = $sale->replicate();
        $copy->public_token = 'Zz1xXx2yYy3wWw4V';
        // Outside the losing copy's transaction, as it would be in life.
        DB::afterRollBack(fn () => $copy->saveQuietly());

        throw new UniqueConstraintViolationException('x', '', [], new Exception('Duplicate entry'));
    });

    expect(stuckSync($ctx, ['offline_id' => 'twice'])['status'])->toBe('duplicate')
        ->and(PosSyncRejection::count())->toBe(0);

    PosSale::flushEventListeners();
});

test('another shop\'s sale with the same short reference never hides this one', function () {
    $ctx = stuckContext();
    $theirs = stockTakeContext();
    Sanctum::actingAs($ctx['owner'], ['pos']);
    PosSale::create([
        'vendor_id' => $theirs['vendor']->id, 'store_id' => $theirs['store']->id, 'cashier_id' => $theirs['owner']->id,
        'reference' => 'POS-'.strtoupper(substr(md5('clash'), 0, 8)),
        'subtotal' => 1, 'total' => 1, 'payment_method' => 'cash', 'amount_tendered' => 1, 'status' => 'completed',
    ]);

    // Saved under its own full id, with a fresh reference.
    expect(stuckSync($ctx, ['offline_id' => 'clash'])['status'])->toBe('synced')
        ->and(PosSale::where('vendor_id', $ctx['vendor']->id)->sole()->offline_id)->toBe('clash')
        ->and(PosSyncRejection::outstanding()->count())->toBe(0);
});

test('the update clears only the false alarms', function () {
    $ctx = stuckContext();
    stuckSync($ctx, ['offline_id' => 'saved']);

    foreach (['saved', 'missing'] as $id) {
        PosSyncRejection::create([
            'vendor_id' => $ctx['vendor']->id, 'offline_id' => $id, 'status' => 'error',
            'payload' => [], 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
    }

    $migration = require database_path('migrations/2027_01_01_120000_say_why_an_offline_sale_was_refused.php');
    $migration->down();
    $migration->up();

    expect(PosSyncRejection::outstanding()->pluck('offline_id')->all())->toBe(['missing'])
        ->and(PosSyncRejection::where('offline_id', 'saved')->value('pos_sale_id'))->toBe(PosSale::sole()->id);
});
