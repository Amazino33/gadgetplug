<?php

// Phase 5a of the statement build: count schedules, list counts for the branch
// (picked up by whoever opens them), the daily target, the banner, per-branch
// QR codes, staff counting codes, and a code session confined to Stock Take.

use App\Filament\Vendor\Resources\CountSchedules\CountScheduleResource;
use App\Filament\Vendor\Resources\CountSchedules\Pages\ManageCountSchedules;
use App\Models\Aisle;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockTake;
use App\Models\StockTakeCounter;
use App\Models\StockTakeEntry;
use App\Models\StockTakeResult;
use App\Models\StockTakeSchedule;
use App\Models\StockTakeScheduleRun;
use App\Models\StockTakeTask;
use App\Models\Store;
use App\Models\User;
use App\Services\ActiveStore;
use App\Services\StockTake\StockTakeCodes;
use App\Services\StockTake\StockTakeCounter as CountingService;
use App\Services\StockTake\StockTakeCounters;
use App\Services\StockTake\StockTakePending;
use App\Services\StockTake\StockTakeSchedules;
use App\Services\StockTake\StockTakeTarget;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

require_once __DIR__.'/Helpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-12-07 09:00:00')); // Monday, 10:00 in Lagos
afterEach(fn () => Carbon::setTestNow());

function scSchedule(array $ctx, array $over = []): StockTakeSchedule
{
    return StockTakeSchedule::create(array_merge([
        'vendor_id' => $ctx['vendor']->id,
        'store_id' => $ctx['store']->id,
        'name' => 'Weekly count',
        'scope' => StockTakeSchedule::SCOPE_EVERYTHING,
        'frequency' => StockTakeSchedule::WEEKLY,
        'weekday' => 1,
        'starts_on' => '2026-12-01',
        'window_days' => 3,
        'created_by' => $ctx['admin']->id,
    ], $over));
}

function scCount(array $ctx, User $user, StockTakeTask $task, Product $product, string $qty = '5'): StockTakeEntry
{
    $piece = ProductUnit::where('product_id', $product->id)->where('is_base', true)->firstOrFail();
    $area = $task->aisles()->first();

    return app(CountingService::class)->save($user, $task->fresh(), $area, $product, [['unit_id' => $piece->id, 'qty' => $qty]]);
}

function scPanelAs(array $ctx, User $user): void
{
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($ctx['vendor']);
    setPermissionsTeamId($ctx['vendor']->id);
    ActiveStore::set($ctx['vendor'], $user, $ctx['store']->id);
}

// ── When a schedule comes due ───────────────────────────────────────────────

test('weekly, monthly and every-few-days schedules come due on the right days, never before they start', function () {
    $ctx = stockTakeContext();

    $weekly = scSchedule($ctx, ['weekday' => 1]);
    expect(StockTakeSchedules::isDue($weekly, '2026-12-07'))->toBeTrue()   // a Monday
        ->and(StockTakeSchedules::isDue($weekly, '2026-12-08'))->toBeFalse()
        ->and(StockTakeSchedules::isDue($weekly, '2026-11-30'))->toBeFalse(); // before it starts

    $monthly = scSchedule($ctx, ['frequency' => StockTakeSchedule::MONTHLY, 'weekday' => null, 'month_day' => 31]);
    expect(StockTakeSchedules::isDue($monthly, '2026-12-31'))->toBeTrue()
        ->and(StockTakeSchedules::isDue($monthly, '2027-02-28'))->toBeTrue()   // the month's last day
        ->and(StockTakeSchedules::isDue($monthly, '2027-02-27'))->toBeFalse();

    $every3 = scSchedule($ctx, ['frequency' => StockTakeSchedule::EVERY_N_DAYS, 'weekday' => null, 'interval_days' => 3]);
    expect(StockTakeSchedules::isDue($every3, '2026-12-01'))->toBeTrue()
        ->and(StockTakeSchedules::isDue($every3, '2026-12-04'))->toBeTrue()
        ->and(StockTakeSchedules::isDue($every3, '2026-12-05'))->toBeFalse();
});

// ── Running ─────────────────────────────────────────────────────────────────

test('a run opens a count for the branch with list tasks nobody has picked up yet, once a day however often it is called', function () {
    $ctx = stockTakeContext();
    $products = collect(range(1, 30))->map(fn ($i) => stProduct($ctx, "Phone {$i}", 2));
    scSchedule($ctx);

    $engine = app(StockTakeSchedules::class);

    expect($engine->runDue('2026-12-07'))->toBe(1)
        ->and($engine->runDue('2026-12-07'))->toBe(0);

    $stockTake = StockTake::sole();
    $tasks = StockTakeTask::query()->where('stock_take_id', $stockTake->id)->get();

    expect($stockTake->isOpen())->toBeTrue()
        ->and($stockTake->end_date->toDateString())->toBe('2026-12-09')   // 3 days: 7th, 8th, 9th
        ->and($stockTake->scope_product_ids)->toBeNull()                   // everything
        ->and($tasks)->toHaveCount(2)                                      // 30 products in tasks of 25
        ->and($tasks->every(fn (StockTakeTask $t) => $t->isForStore() && $t->isListed() && $t->isQuick()))->toBeTrue()
        ->and($tasks->sum(fn ($t) => $t->products()->count()))->toBe(30)
        ->and(StockTakeScheduleRun::count())->toBe(1);
});

test('each schedule splits its count into tasks of its own size', function () {
    $ctx = stockTakeContext();
    collect(range(1, 30))->each(fn ($i) => stProduct($ctx, "P{$i}"));
    scSchedule($ctx, ['task_size' => 10]);

    app(StockTakeSchedules::class)->runDue('2026-12-07');

    expect(StockTakeTask::count())->toBe(3)
        ->and(StockTakeTask::all()->every(fn ($task) => $task->products()->count() === 10))->toBeTrue();
});

test('everything includes this branch\'s own products at zero, and anything below zero here', function () {
    $ctx = stockTakeContext();
    $other = Store::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Itel Home', 'slug' => 'itel-home-'.uniqid()]);

    $zeroHere = stProduct($ctx, 'Zero, home here', 0);
    $negative = stProduct($ctx, 'Below zero here', 0);
    $negative->update(['store_id' => $other->id]);
    \App\Models\ProductStoreStock::updateOrCreate(['product_id' => $negative->id, 'store_id' => $ctx['store']->id], ['quantity' => -3, 'reserved' => 0]);
    $zeroElsewhere = stProduct($ctx, 'Zero, home elsewhere', 0);
    $zeroElsewhere->update(['store_id' => $other->id]);
    $archived = stProduct($ctx, 'Archived, zero', 0);
    $archived->update(['status' => 'archived']);
    $archivedHeld = stProduct($ctx, 'Archived, still 4 here', 4);
    $archivedHeld->update(['status' => 'archived']);

    // Even on a shelf map, an archived product at zero is not counted.
    $aisle = stAisle($ctx, 'Aisle 1');
    \DB::table('aisle_products')->insert(['vendor_id' => $ctx['vendor']->id, 'aisle_id' => $aisle->id, 'product_id' => $archived->id, 'mapped_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    $phones = Category::create(['name' => 'Phones', 'vendor_id' => $ctx['vendor']->id]);
    $archivedHeld->update(['category_id' => $phones->id]);
    $archived->update(['category_id' => $phones->id]);

    $ids = StockTakeSchedules::productsFor(scSchedule($ctx));
    $inCategory = StockTakeSchedules::productsFor(scSchedule($ctx, ['scope' => StockTakeSchedule::SCOPE_CATEGORIES, 'scope_ids' => [$phones->id]]));

    expect($ids)->toContain($zeroHere->id)
        ->toContain($negative->id)
        ->toContain($archivedHeld->id)
        ->not->toContain($zeroElsewhere->id)
        ->not->toContain($archived->id)
        ->and($inCategory->all())->toBe([$archivedHeld->id]);
});

test('missed runs are not piled up: the most recent missed occurrence runs once, late, marked as a catch-up', function () {
    $ctx = stockTakeContext();
    stProduct($ctx, 'A');

    Carbon::setTestNow('2026-11-20 10:00:00');
    scSchedule($ctx, ['starts_on' => '2026-11-23', 'window_days' => 2]);   // Mondays

    // Nothing ran on Mon 23 Nov, Mon 30 Nov or Mon 7 Dec. Wednesday 9 Dec:
    Carbon::setTestNow('2026-12-09 09:00:00');
    $engine = app(StockTakeSchedules::class);

    expect($engine->runDue('2026-12-09'))->toBe(1)
        ->and($engine->runDue('2026-12-09'))->toBe(0);

    $run = StockTakeScheduleRun::sole();
    expect($run->run_on->toDateString())->toBe('2026-12-07')
        ->and($run->is_catch_up)->toBeTrue()
        ->and($run->note)->toContain('Catch-up for Mon 7 Dec')
        // The staff still get their days: from the day it really ran.
        ->and(StockTake::sole()->end_date->toDateString())->toBe('2026-12-10');

    // Next Monday is on time, not a catch-up.
    Carbon::setTestNow('2026-12-14 09:00:00');
    expect($engine->runDue('2026-12-14'))->toBe(1)
        ->and(StockTakeScheduleRun::query()->whereDate('run_on', '2026-12-14')->sole()->is_catch_up)->toBeFalse();
});

test('nothing from while a schedule was paused, or before it was set up, is caught up', function () {
    $ctx = stockTakeContext();
    stProduct($ctx, 'A');
    $engine = app(StockTakeSchedules::class);

    // Set up on Wednesday 9 Dec, starting back on 1 Dec: Mon 7 Dec is before it existed.
    Carbon::setTestNow('2026-12-09 09:00:00');
    $late = scSchedule($ctx, ['starts_on' => '2026-12-01']);
    expect($engine->runDue('2026-12-09'))->toBe(0);

    // Paused through Mon 14 Dec, turned back on Tuesday 15 Dec: Mon 14 Dec is not caught up.
    $paused = scSchedule($ctx, ['name' => 'Paused one', 'starts_on' => '2026-12-01', 'is_paused' => true]);
    Carbon::setTestNow('2026-12-15 09:00:00');
    $paused->update(['is_paused' => false, 'counts_from' => '2026-12-15']);

    $engine->runDue('2026-12-15');

    expect($paused->runs()->count())->toBe(0)
        // The other one was on through Mon 14 Dec and missed it: that is caught up.
        ->and($late->runs()->sole()->is_catch_up)->toBeTrue();
});

test('chosen products, aisles and categories become the count\'s list; services never do', function () {
    $ctx = stockTakeContext();
    $phone = stProduct($ctx, 'Itel A70');
    $other = stProduct($ctx, 'Charger');
    $service = stProduct($ctx, 'Screen repair');
    $service->update(['is_service' => true]);

    $phones = Category::create(['name' => 'Phones', 'vendor_id' => $ctx['vendor']->id]);
    $phone->update(['category_id' => $phones->id]);

    $aisle = stAisle($ctx, 'Aisle 1');
    \DB::table('aisle_products')->insert(['vendor_id' => $ctx['vendor']->id, 'aisle_id' => $aisle->id, 'product_id' => $other->id, 'mapped_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    $ids = fn (array $over) => StockTakeSchedules::productsFor(scSchedule($ctx, $over))->sort()->values()->all();

    expect($ids(['scope' => StockTakeSchedule::SCOPE_PRODUCTS, 'scope_ids' => [$phone->id, $service->id]]))->toBe([$phone->id])
        ->and($ids(['scope' => StockTakeSchedule::SCOPE_CATEGORIES, 'scope_ids' => [$phones->id]]))->toBe([$phone->id])
        ->and($ids(['scope' => StockTakeSchedule::SCOPE_AISLES, 'scope_ids' => [$aisle->id]]))->toBe([$other->id]);

    // A main category takes in its sub-categories; a sub-category only itself.
    $chargers = Category::create(['name' => 'Chargers', 'vendor_id' => $ctx['vendor']->id, 'parent_id' => $phones->id]);
    $other->update(['category_id' => $chargers->id]);

    expect($ids(['scope' => StockTakeSchedule::SCOPE_CATEGORIES, 'scope_ids' => [$phones->id]]))->toBe([$phone->id, $other->id])
        ->and($ids(['scope' => StockTakeSchedule::SCOPE_CATEGORIES, 'scope_ids' => [$chargers->id]]))->toBe([$other->id]);
});

test('a schedule saved on a shared category keeps counting its products before, during and after the split', function () {
    $ctx = stockTakeContext();
    $phone = stProduct($ctx, 'Itel A70');
    $tv = stProduct($ctx, 'TV');
    $shared = Category::create(['name' => 'Shared phones']);
    // As the live rows are before the split: on the shared category itself.
    \DB::table('products')->where('id', $phone->id)->update(['category_id' => $shared->id]);
    $schedule = scSchedule($ctx, ['scope' => StockTakeSchedule::SCOPE_CATEGORIES, 'scope_ids' => [$shared->id]]);
    $counted = fn () => StockTakeSchedules::productsFor($schedule->fresh())->all();

    expect($counted())->toBe([$phone->id]);

    // A product saved between deploying and splitting is already on the copy.
    $phone->refresh()->update(['category_id' => $shared->id, 'name' => 'Itel A70 Pro']);
    $copyId = (int) $phone->fresh()->category_id;
    expect($counted())->toBe([$phone->id]);

    $this->artisan('categories:split-per-shop')->assertSuccessful();
    expect($schedule->fresh()->scope_ids)->toBe([$shared->id]);

    $this->artisan('categories:split-per-shop', ['--force' => true])->assertSuccessful();
    $own = $schedule->fresh()->scope_ids;
    expect($own)->toBe([(int) $phone->fresh()->category_id])
        ->and($own)->not->toBe([$shared->id])
        ->and(Category::find($own[0])->vendor_id)->toBe($ctx['vendor']->id)
        ->and($counted())->toBe([$phone->id]);

    $this->artisan('categories:split-per-shop', ['--undo' => true, '--force' => true])->assertSuccessful();
    expect($schedule->fresh()->scope_ids)->toBe([$shared->id])
        ->and($counted())->toBe([$phone->id]);
});

test('dearest first lists the task\'s products by price, highest first', function () {
    $ctx = stockTakeContext();
    $cheap = stProduct($ctx, 'Cheap');
    $dear = stProduct($ctx, 'Dear');
    $dear->update(['price' => 250000]);

    scSchedule($ctx, ['scope' => StockTakeSchedule::SCOPE_PRODUCTS, 'scope_ids' => [$cheap->id, $dear->id], 'high_value_first' => true]);
    app(StockTakeSchedules::class)->runDue('2026-12-07');

    expect(StockTakeTask::sole()->listedProductIds())->toBe([$dear->id, $cheap->id]);
});

test('a schedule due while a count is open feeds it: skips what is counted or already on a task, and moves the end out', function () {
    $ctx = stockTakeContext();
    $a = stProduct($ctx, 'A');
    $b = stProduct($ctx, 'B');
    $c = stProduct($ctx, 'C');
    $engine = app(StockTakeSchedules::class);

    // Monday: A and B on one task; A counted, the task still open.
    scSchedule($ctx, ['name' => 'Phones', 'scope' => StockTakeSchedule::SCOPE_PRODUCTS, 'scope_ids' => [$a->id, $b->id], 'window_days' => 2]);
    $engine->runDue('2026-12-07');
    $first = app(\App\Services\StockTake\StockTakeTaskPickup::class)->claim($ctx['keeperA'], StockTakeTask::sole());
    scCount($ctx, $ctx['keeperA'], $first, $a);

    // Tuesday: A, B and C due. A and B are on the open task: only C is new.
    scSchedule($ctx, ['name' => 'Daily', 'scope' => StockTakeSchedule::SCOPE_PRODUCTS, 'scope_ids' => [$a->id, $b->id, $c->id], 'frequency' => StockTakeSchedule::DAILY, 'weekday' => null, 'starts_on' => '2026-12-08', 'window_days' => 4]);
    $engine->runDue('2026-12-08');

    $stockTake = StockTake::sole();
    $second = StockTakeTask::query()->whereKeyNot($first->id)->sole();

    expect($second->stock_take_id)->toBe($stockTake->id)
        ->and($second->listedProductIds())->toBe([$c->id])
        ->and($stockTake->end_date->toDateString())->toBe('2026-12-11')
        ->and(collect($stockTake->scope_product_ids)->sort()->values()->all())->toBe(collect([$a->id, $b->id, $c->id])->sort()->values()->all());

    // The first task is handed in with only A counted (A waits for a decision).
    $first->update(['status' => StockTakeTask::STATUS_SUBMITTED, 'submitted_at' => now()]);
    StockTakeResult::create([
        'vendor_id' => $ctx['vendor']->id, 'store_id' => $ctx['store']->id, 'stock_take_id' => $stockTake->id,
        'stock_take_task_id' => $first->id, 'product_id' => $a->id, 'total_counted_base' => 5,
        'counted_at' => now(), 'system_qty_at_count' => 50, 'variance_qty' => -45,
    ]);

    // Wednesday: A is counted (skipped); B is on no open task any more (added); C is still on its task.
    $engine->runDue('2026-12-09');
    $third = StockTakeTask::query()->whereNotIn('id', [$first->id, $second->id])->sole();

    expect(StockTake::count())->toBe(1)
        ->and($third->listedProductIds())->toBe([$b->id]);
});

test('a scheduled count closes itself once every task is in and every result decided, not before', function () {
    $ctx = stockTakeContext();
    $a = stProduct($ctx, 'A');
    scSchedule($ctx, ['scope' => StockTakeSchedule::SCOPE_PRODUCTS, 'scope_ids' => [$a->id]]);

    $engine = app(StockTakeSchedules::class);
    $engine->runDue('2026-12-07');
    $stockTake = StockTake::sole();
    $task = StockTakeTask::sole();

    expect($engine->closeIfFinished($stockTake))->toBeFalse();

    $task->update(['status' => StockTakeTask::STATUS_SUBMITTED, 'submitted_at' => now()]);
    $result = StockTakeResult::create([
        'vendor_id' => $ctx['vendor']->id, 'store_id' => $ctx['store']->id, 'stock_take_id' => $stockTake->id,
        'stock_take_task_id' => $task->id, 'product_id' => $a->id, 'total_counted_base' => 50,
        'counted_at' => now(), 'system_qty_at_count' => 50, 'variance_qty' => 0,
    ]);

    expect($engine->closeIfFinished($stockTake->fresh()))->toBeFalse();   // waiting for a decision

    $result->update(['status' => StockTakeResult::STATUS_APPROVED]);

    expect($engine->closeIfFinished($stockTake->fresh()))->toBeTrue()
        ->and($stockTake->fresh()->isOpen())->toBeFalse();
});

test('people who count at the branch get a notice in the panel when a schedule makes tasks', function () {
    $ctx = stockTakeContext();
    stProduct($ctx, 'A');
    scSchedule($ctx);

    app(StockTakeSchedules::class)->runDue('2026-12-07');

    expect($ctx['keeperA']->fresh()->notifications()->count())->toBe(1)
        ->and($ctx['owner']->fresh()->notifications()->count())->toBe(0);
});

// ── Picking up a branch task, and counting a list ───────────────────────────

test('anyone who counts at the branch sees the task; the first to open it takes it, and the next is refused', function () {
    $ctx = stockTakeContext();
    stProduct($ctx, 'A');
    scSchedule($ctx);
    app(StockTakeSchedules::class)->runDue('2026-12-07');
    $task = StockTakeTask::sole();

    $home = $this->actingAs($ctx['keeperB'])->getJson("/stock-take/{$ctx['vendor']->slug}/api/home")->assertOk()->json('tasks');
    expect(collect($home)->firstWhere('id', $task->id))->toMatchArray(['for_store' => true, 'listed' => true]);

    $this->actingAs($ctx['keeperA'])->getJson("/stock-take/{$ctx['vendor']->slug}/api/tasks/{$task->id}")->assertOk();
    expect($task->fresh()->assigned_to)->toBe($ctx['keeperA']->id);

    $this->actingAs($ctx['keeperB'])->getJson("/stock-take/{$ctx['vendor']->slug}/api/tasks/{$task->id}")->assertForbidden();
});

test('a list count takes only the products on its list; each line records who counted it', function () {
    $ctx = stockTakeContext();
    $on = stProduct($ctx, 'On the list');
    $off = stProduct($ctx, 'Not on it');
    scSchedule($ctx, ['scope' => StockTakeSchedule::SCOPE_PRODUCTS, 'scope_ids' => [$on->id]]);
    app(StockTakeSchedules::class)->runDue('2026-12-07');
    $task = app(\App\Services\StockTake\StockTakeTaskPickup::class)->claim($ctx['keeperA'], StockTakeTask::sole());

    $entry = scCount($ctx, $ctx['keeperA'], $task, $on);
    expect($entry->counted_by)->toBe($ctx['keeperA']->id);

    expect(fn () => scCount($ctx, $ctx['keeperA'], $task, $off))->toThrow(ValidationException::class, 'is not on this count');

    $pack = app(\App\Services\StockTake\StockTakePack::class)->build($task->fresh());
    expect($pack['task']['list'])->toBe([$on->id])
        ->and($pack['task']['quick'])->toBeTrue();
});

// ── Daily target ────────────────────────────────────────────────────────────

test('the daily target spreads what is left at the start of the day over the days left, and goes overdue after the end', function () {
    $ctx = stockTakeContext();
    $products = collect(range(1, 10))->map(fn ($i) => stProduct($ctx, "P{$i}"));
    scSchedule($ctx, ['scope' => StockTakeSchedule::SCOPE_PRODUCTS, 'scope_ids' => $products->pluck('id')->all(), 'window_days' => 5]);
    app(StockTakeSchedules::class)->runDue('2026-12-07');
    $stockTake = StockTake::sole();
    $task = app(\App\Services\StockTake\StockTakeTaskPickup::class)->claim($ctx['keeperA'], StockTakeTask::sole());

    // Day 1 of 5: 10 to count, target 2; 3 counted.
    $products->take(3)->each(fn ($p) => scCount($ctx, $ctx['keeperA'], $task, $p));
    expect(StockTakeTarget::for($stockTake, '2026-12-07'))->toMatchArray([
        'remaining' => 7, 'done_today' => 3, 'target_today' => 2, 'days_left' => 5, 'status' => 'on_track',
    ]);

    // Day 3 of 5: 7 left over 3 days → 3 today; none counted yet.
    Carbon::setTestNow('2026-12-09 09:00:00');
    expect(StockTakeTarget::for($stockTake, '2026-12-09'))->toMatchArray([
        'remaining' => 7, 'done_today' => 0, 'target_today' => 3, 'days_left' => 3, 'status' => 'behind',
    ]);

    // After the end with products left.
    Carbon::setTestNow('2026-12-12 09:00:00');
    expect(StockTakeTarget::for($stockTake, '2026-12-12')['status'])->toBe('overdue');
});

test('the banner and the menu badge show a waiting count: X of Y done today', function () {
    $ctx = stockTakeContext();
    collect(range(1, 4))->each(fn ($i) => stProduct($ctx, "P{$i}"));
    scSchedule($ctx, ['window_days' => 2]);
    app(StockTakeSchedules::class)->runDue('2026-12-07');

    $pending = StockTakePending::for($ctx['keeperA'], $ctx['vendor']);
    expect($pending)->toMatchArray(['tasks' => 1, 'started' => false])
        ->and($pending['target'])->toMatchArray(['done_today' => 0, 'target_today' => 2]);

    scPanelAs($ctx, $ctx['keeperA']);
    $this->get(\Filament\Pages\Dashboard::getUrl(tenant: $ctx['vendor']))
        ->assertSee('You have a pending stock count')
        ->assertSee('0 of 2 done today');
});

// ── The schedules page ──────────────────────────────────────────────────────

test('count schedules are for those who may set them up at the branch; a storekeeper may not', function () {
    $ctx = stockTakeContext();

    scPanelAs($ctx, $ctx['admin']);
    expect(CountScheduleResource::canAccess())->toBeTrue();

    scPanelAs($ctx, $ctx['keeperA']);
    expect(CountScheduleResource::canAccess())->toBeFalse();
});

test('a manager sets up a schedule on the page; it belongs to the branch on screen', function () {
    $ctx = stockTakeContext();
    scPanelAs($ctx, $ctx['admin']);

    Livewire::test(ManageCountSchedules::class)
        ->callAction('create', data: [
            'name' => 'Phones every Monday',
            'scope' => StockTakeSchedule::SCOPE_EVERYTHING,
            'frequency' => StockTakeSchedule::WEEKLY,
            'weekday' => 1,
            'starts_on' => '2026-12-07',
            'window_days' => 2,
            'high_value_first' => true,
        ])
        ->assertHasNoActionErrors();

    expect(StockTakeSchedule::sole())->toMatchArray([
        'store_id' => $ctx['store']->id, 'vendor_id' => $ctx['vendor']->id, 'weekday' => 1,
        'month_day' => null, 'interval_days' => null, 'high_value_first' => true, 'created_by' => $ctx['admin']->id,
    ]);
});

// ── Branch QR codes and counting codes ──────────────────────────────────────

test('a branch\'s QR lists only that branch\'s counters and staff with a code', function () {
    $ctx = stockTakeContext();
    $other = Store::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Itel Home', 'slug' => 'itel-home-'.uniqid()]);

    $here = app(StockTakeCounters::class)->add($ctx['owner'], $ctx['vendor'], 'Counter Here', null, [$ctx['store']->id]);
    app(StockTakeCounters::class)->add($ctx['owner'], $ctx['vendor'], 'Counter There', null, [$other->id]);
    app(StockTakeCodes::class)->give($ctx['owner'], $ctx['vendor'], $ctx['keeperA']);

    $url = app(StockTakeCounters::class)->storeJoinUrl($ctx['store']);

    $this->get($url)->assertOk()
        ->assertSee('Counter Here')
        ->assertSee($ctx['keeperA']->name)
        ->assertDontSee('Counter There')
        ->assertDontSee($ctx['keeperB']->name);   // counts here, but has no code

    $this->get(str_replace('k=', 'k=x', $url))->assertNotFound();
});

test('a new QR for one branch stops only that branch\'s printed QR', function () {
    $ctx = stockTakeContext();
    $other = Store::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Itel Home', 'slug' => 'itel-home-'.uniqid()]);
    $counters = app(StockTakeCounters::class);

    $hereOld = $counters->storeJoinUrl($ctx['store']);
    $there = $counters->storeJoinUrl($other);

    $counters->rotateStoreJoinKey($ctx['owner'], $ctx['store']);

    $this->get($hereOld)->assertNotFound();
    $this->get($there)->assertOk();
    $this->get($counters->storeJoinUrl($ctx['store']->fresh()))->assertOk();
});

test('the shop-wide QR works until the owner retires it, then never again', function () {
    $ctx = stockTakeContext();
    $counters = app(StockTakeCounters::class);
    $url = $counters->joinUrl($ctx['vendor']);

    $this->get($url)->assertOk();

    $counters->retireShopQr($ctx['owner'], $ctx['vendor']);

    $this->get($url)->assertNotFound();
    expect($counters->joinUrl($ctx['vendor']->fresh()))->toBeNull();
});

test('staff signed in with a counting code reach Stock Take and nothing else', function () {
    $ctx = stockTakeContext();
    $code = app(StockTakeCodes::class)->give($ctx['owner'], $ctx['vendor'], $ctx['keeperA']);
    $url = app(StockTakeCounters::class)->storeJoinUrl($ctx['store']);
    $key = \Illuminate\Support\Str::after($url, 'k=');

    $this->post(route('stock-take.store-join.attempt', ['vendor' => $ctx['vendor']->slug, 'store' => $ctx['store']->id, 'k' => $key]), [
        'counter' => 's'.$ctx['keeperA']->id,
        'code' => $code,
    ])->assertRedirect(route('stock-take.index', ['vendor' => $ctx['vendor']->slug]));

    $this->assertAuthenticatedAs($ctx['keeperA']);

    // The app offers Sign out, not "Back to panel".
    $this->get(route('stock-take.index', ['vendor' => $ctx['vendor']->slug]))->assertOk()->assertSee('"isCounter":true', false);

    // The panel sends them back to Stock Take; JSON elsewhere is refused.
    $this->get("/plug/{$ctx['vendor']->slug}")->assertRedirect(route('stock-take.index', ['vendor' => $ctx['vendor']->slug]));
    $this->getJson('/sales-point')->assertForbidden();
});

test('wrong codes are logged, and five lock the person out for five minutes', function () {
    $ctx = stockTakeContext();
    $code = app(StockTakeCodes::class)->give($ctx['owner'], $ctx['vendor'], $ctx['keeperA']);
    $codes = app(StockTakeCodes::class);
    $wrong = $code === '000000' ? '111111' : '000000';

    foreach (range(1, 5) as $i) {
        expect(fn () => $codes->attempt($ctx['store'], 's'.$ctx['keeperA']->id, $wrong))->toThrow(ValidationException::class);
    }

    expect(fn () => $codes->attempt($ctx['store'], 's'.$ctx['keeperA']->id, $code))->toThrow(ValidationException::class, 'Too many wrong codes')
        ->and(\Spatie\Activitylog\Models\Activity::query()->where('log_name', 'stock_take_sign_in')->count())->toBe(5);

    Carbon::setTestNow(now()->addMinutes(6));
    expect($codes->attempt($ctx['store'], 's'.$ctx['keeperA']->id, $code)->id)->toBe($ctx['keeperA']->id);
});

test('a staff code can only be given to someone who counts here, by someone who manages counters', function () {
    $ctx = stockTakeContext();
    $outsider = User::factory()->create();

    expect(fn () => app(StockTakeCodes::class)->give($ctx['owner'], $ctx['vendor'], $outsider))->toThrow(ValidationException::class)
        ->and(fn () => app(StockTakeCodes::class)->give($ctx['keeperB'], $ctx['vendor'], $ctx['keeperA']))->toThrow(\Illuminate\Auth\Access\AuthorizationException::class);
});
