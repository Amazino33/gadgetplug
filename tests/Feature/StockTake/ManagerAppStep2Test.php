<?php

use App\Filament\Vendor\Resources\StockTakes\Pages\ListStockTakes;
use App\Filament\Vendor\Resources\StockTakes\StockTakeResource;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\StockTake;
use App\Models\StockTakeResult;
use App\Models\StockTakeTask;
use App\Models\StockTakeUnknownItem;
use App\Services\ActiveStore;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

require_once __DIR__ . '/Helpers.php';
require_once __DIR__ . '/StockTakePlanningHelpers.php';
require_once __DIR__ . '/StockTakeApprovalHelpers.php';

uses(RefreshDatabase::class);

/**
 * Step 2 of the Stock Take app: running all of a stock take in it — tasks
 * and counters, not counted, not in the system, finishing, carrying over —
 * and the shop's switch between the app and the classic page.
 */

function s2Url(array $ctx, $st, string $path): string
{
    return "/stock-take/{$ctx['vendor']->slug}/api/manage/{$st->id}{$path}";
}

/** Two aisles with a product each, a stock take open, nothing counted. */
function s2Shop(): array
{
    $ctx   = stockTakeContext();
    $milk  = stProduct($ctx, 'Peak Milk', 50);
    $sugar = stProduct($ctx, 'Dangote Sugar', 30);
    $a1    = stAisle($ctx, 'Aisle 1');
    $a2    = stAisle($ctx, 'Aisle 2');
    stMap($ctx, $a1, $milk);
    stMap($ctx, $a2, $sugar);
    $st    = stOpen($ctx);

    return [$ctx, $st, $a1, $a2, $milk, $sugar];
}

test('Tasks: the aisles, the people who may count, and the tasks', function () {
    [$ctx, $st, $a1, $a2] = s2Shop();

    $data = $this->actingAs($ctx['owner'])->getJson(s2Url($ctx, $st, '/tasks'))->assertOk()->json();

    expect(collect($data['aisles'])->pluck('label')->all())->toContain('Aisle 1', 'Aisle 2')
        ->and(collect($data['people'])->pluck('id'))->toContain($ctx['keeperA']->id)
        ->and($data['tasks'])->toBe([]);
});

test('a count task is given from the app, and its aisle is then held', function () {
    [$ctx, $st, $a1] = s2Shop();

    $data = $this->actingAs($ctx['owner'])
        ->postJson(s2Url($ctx, $st, '/tasks'), ['aisle_ids' => [$a1->id], 'assigned_to' => $ctx['keeperA']->id, 'due_date' => '2026-11-25'])
        ->assertOk()->json();

    expect($data['notice']['message'])->toBe("Count task given to {$ctx['keeperA']->name}")
        ->and($data['tasks'])->toHaveCount(1)
        ->and(collect($data['aisles'])->firstWhere('id', $a1->id)['heldBy'])->toBe($ctx['keeperA']->name)
        ->and($data['overview']['counts']['openTasks'])->toBe(1);
});

test('a Quick count is given from the app, and can be cancelled', function () {
    [$ctx, $st] = s2Shop();

    $this->actingAs($ctx['owner'])->postJson(s2Url($ctx, $st, '/tasks'), ['quick' => true, 'assigned_to' => $ctx['keeperB']->id])->assertOk();
    $task = StockTakeTask::where('stock_take_id', $st->id)->sole();

    $this->actingAs($ctx['owner'])->postJson(s2Url($ctx, $st, "/tasks/{$task->id}/cancel"))->assertOk();

    expect($task->fresh()->status)->toBe(StockTakeTask::STATUS_CANCELLED);
});

test('a counter is added on the spot, with a code, and can be given the task', function () {
    [$ctx, $st, $a1] = s2Shop();

    $made = $this->actingAs($ctx['owner'])->postJson(s2Url($ctx, $st, '/counters'), ['name' => 'Ngozi Eze'])->assertOk()->json();

    expect($made['code'])->toMatch('/^\d{6}$/')
        ->and($made['person']['name'])->toBe('Ngozi Eze')
        ->and(collect($made['people'])->pluck('id'))->toContain($made['person']['id']);

    $this->actingAs($ctx['owner'])
        ->postJson(s2Url($ctx, $st, '/tasks'), ['aisle_ids' => [$a1->id], 'assigned_to' => $made['person']['id']])
        ->assertOk();
});

test('Not counted lists what is in scope and uncounted, with its aisle', function () {
    [$ctx, $st, $a1, $a2, $milk, $sugar] = s2Shop();
    $task = stPlanner()->assignCount($ctx['admin'], $st, [$a1->id], $ctx['keeperA'], null);
    stCountAndHandIn($ctx, $task, $ctx['keeperA'], [[$a1, $milk, 50]]);

    $products = $this->actingAs($ctx['owner'])->getJson(s2Url($ctx, $st, '/not-counted'))->assertOk()->json('products');

    expect(collect($products)->pluck('id')->all())->toBe([$sugar->id])
        ->and($products[0]['aisles'][0]['label'])->toBe('Aisle 2')
        ->and($products[0]['books'])->toEqual(30);
});

test('Not in the system: link as another barcode, create, and ignore', function () {
    [$ctx, $st, $a1, $a2, $milk] = s2Shop();
    $milk->update(['barcode' => '6150000000001']);
    $mk = fn (string $name, string $code) => StockTakeUnknownItem::create([
        'vendor_id' => $ctx['vendor']->id, 'store_id' => $ctx['store']->id, 'aisle_id' => $a1->id,
        'barcode' => $code, 'name_entered' => $name, 'created_by' => $ctx['keeperA']->id,
    ]);
    $one = $mk('peak milk tin', '6150000000099');
    $two = $mk('blue box', '6150000000077');
    $three = $mk('red box', '6150000000066');

    $items = $this->actingAs($ctx['owner'])->getJson(s2Url($ctx, $st, '/unknown'))->assertOk()->json('items');
    expect($items)->toHaveCount(3);

    $likely = $this->actingAs($ctx['owner'])->getJson(s2Url($ctx, $st, "/unknown/{$one->id}/matches"))->assertOk()->json('products');
    expect(collect($likely)->pluck('id'))->toContain($milk->id);

    $this->actingAs($ctx['owner'])->postJson(s2Url($ctx, $st, "/unknown/{$one->id}/link"), ['product_id' => $milk->id])->assertOk();
    expect($milk->fresh()->barcode)->toBe('6150000000001')
        ->and(ProductBarcode::where('product_id', $milk->id)->pluck('barcode'))->toContain('6150000000099');

    $this->actingAs($ctx['owner'])->postJson(s2Url($ctx, $st, "/unknown/{$two->id}/create"), ['name' => 'Blue Box Soap', 'price' => 700])->assertOk();
    expect(Product::where('vendor_id', $ctx['vendor']->id)->where('barcode', '6150000000077')->value('name'))->toBe('Blue Box Soap');

    $left = $this->actingAs($ctx['owner'])->postJson(s2Url($ctx, $st, '/unknown/ignore'), ['ids' => [$three->id]])->assertOk()->json('items');
    expect($left)->toBe([])->and($three->fresh()->status)->toBe('ignored');
});

test('finishing is refused while counts wait, and done once they are decided', function () {
    [$ctx, $st, $a1, $a2, $milk] = s2Shop();
    $task = stPlanner()->assignCount($ctx['admin'], $st, [$a1->id], $ctx['keeperA'], null);
    stCountAndHandIn($ctx, $task, $ctx['keeperA'], [[$a1, $milk, 48]]);

    $this->actingAs($ctx['owner'])->postJson(s2Url($ctx, $st, '/finish'))->assertUnprocessable()->assertJsonFragment(['1 counted product is waiting for approval. Approve, reject or recount them first.']);

    $this->actingAs($ctx['owner'])->postJson(s2Url($ctx, $st, '/results/' . stResultFor($task, $milk)->id . '/approve'))->assertOk();
    $data = $this->actingAs($ctx['owner'])->postJson(s2Url($ctx, $st, '/finish'))->assertOk()->json();

    expect($data['overview']['isOpen'])->toBeFalse()
        ->and($data['overview']['canCarryOver'])->toBeTrue();

    $url = $this->actingAs($ctx['owner'])
        ->postJson(s2Url($ctx, $st, '/carry-over'), ['name' => 'Leftovers', 'start_date' => '2026-12-01', 'end_date' => '2026-12-07'])
        ->assertOk()->json('url');
    $next = StockTake::where('name', 'Leftovers')->sole();

    expect($url)->toEndWith("/manage/{$next->id}")
        ->and($next->carried_product_ids)->not->toBeEmpty();
});

test('a storekeeper cannot use any of it', function () {
    [$ctx, $st, $a1] = s2Shop();

    $this->actingAs($ctx['keeperA'])->getJson(s2Url($ctx, $st, '/tasks'))->assertForbidden();
    $this->actingAs($ctx['keeperA'])->postJson(s2Url($ctx, $st, '/tasks'), ['aisle_ids' => [$a1->id], 'assigned_to' => $ctx['keeperA']->id])->assertForbidden();
    $this->actingAs($ctx['keeperA'])->postJson(s2Url($ctx, $st, '/finish'))->assertForbidden();
});

test('the shop chooses whether stock takes open in the app or on the classic page', function () {
    [$ctx, $st] = s2Shop();
    test()->actingAs($ctx['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($ctx['vendor']);
    ActiveStore::set($ctx['vendor'], $ctx['owner'], $ctx['store']);

    expect($ctx['vendor']->fresh()->stock_take_opens_app)->toBeTrue()
        ->and(StockTakeResource::openUrl($st))->toEndWith("/stock-take/{$ctx['vendor']->slug}/manage/{$st->id}");

    Livewire::test(ListStockTakes::class)->callAction('opens_in')->assertNotified('Stock takes now open on the classic page');

    Filament::setTenant($ctx['vendor']->fresh());
    expect($ctx['vendor']->fresh()->stock_take_opens_app)->toBeFalse()
        ->and(StockTakeResource::openUrl($st))->toBe(StockTakeResource::getUrl('view', ['record' => $st]));

    Livewire::test(ListStockTakes::class)->callAction('opens_in')->assertNotified('Stock takes now open in the app');
    expect($ctx['vendor']->fresh()->stock_take_opens_app)->toBeTrue();
});

test('only the owner may flip the switch', function () {
    [$ctx] = s2Shop();
    test()->actingAs($ctx['admin']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($ctx['vendor']);
    ActiveStore::set($ctx['vendor'], $ctx['admin'], $ctx['store']);

    Livewire::test(ListStockTakes::class)->assertActionHidden('opens_in');
});

test('a manager sees what a counter has recorded so far, before it is handed in', function () {
    [$ctx, $st, $a1, $a2, $milk, $sugar] = s2Shop();
    $this->actingAs($ctx['owner'])->postJson(s2Url($ctx, $st, '/tasks'), ['aisle_ids' => [$a1->id, $a2->id], 'assigned_to' => $ctx['keeperA']->id])->assertOk();
    $task = StockTakeTask::where('stock_take_id', $st->id)->sole();

    $set = fn ($aisle, $product, string $qty) => [
        'id' => (string) Illuminate\Support\Str::uuid(), 'type' => 'set', 'aisle_id' => $aisle->id, 'product_id' => $product->id,
        'lines' => [['unit_id' => (int) App\Models\ProductUnit::where('product_id', $product->id)->where('is_base', true)->value('id'), 'qty' => $qty]],
        'counted_at' => now()->toIso8601ZuluString(), 'device_counted_at' => now()->toIso8601ZuluString(),
    ];

    // The phone sends two counts up, and says three more are still waiting.
    $this->actingAs($ctx['keeperA'])
        ->postJson("/stock-take/{$ctx['vendor']->slug}/api/tasks/{$task->id}/sync", [
            'device' => 'phone-1', 'waiting' => 5, 'ops' => [$set($a1, $milk, '40'), $set($a2, $sugar, '12')],
        ])->assertOk();

    $mine = collect($this->actingAs($ctx['owner'])->getJson(s2Url($ctx, $st, '/tasks'))->assertOk()->json('tasks'))->sole();

    expect($mine['isOpen'])->toBeTrue()
        ->and($mine['recorded'])->toBe(2)
        ->and($mine['lastAt'])->not->toBeNull()
        ->and($mine['phone']['pending'])->toBe(3);

    $seen = $this->actingAs($ctx['owner'])->getJson(s2Url($ctx, $st, "/tasks/{$task->id}/entries"))->assertOk()->json();

    expect(collect($seen['entries'])->pluck('counted', 'productId')->all())->toEqual([$milk->id => 40, $sugar->id => 12])
        ->and(collect($seen['entries'])->pluck('aisle')->all())->toContain($a1->label(), $a2->label())
        ->and($seen['pending'])->toBe(3);

    // Nothing to decide yet: the gap is worked out when it is handed in.
    expect(StockTakeResult::where('stock_take_id', $st->id)->count())->toBe(0);

    // Not for a storekeeper, and not another stock take's task.
    $this->actingAs($ctx['keeperB'])->getJson(s2Url($ctx, $st, "/tasks/{$task->id}/entries"))->assertForbidden();
    $other = stStockTake($ctx, ['name' => 'Another', 'status' => StockTake::STATUS_CLOSED]);
    $this->actingAs($ctx['owner'])->getJson(s2Url($ctx, $other, "/tasks/{$task->id}/entries"))->assertNotFound();
});
