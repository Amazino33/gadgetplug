<?php

declare(strict_types=1);

namespace App\Services\StockTake;

use App\Models\Aisle;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockTake;
use App\Models\StockTakeResult;
use App\Models\StockTakeSchedule;
use App\Models\StockTakeScheduleRun;
use App\Models\StockTakeTask;
use App\Models\User;
use App\Support\Pos\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Runs count schedules (decision 1 of Phase 5).
 *
 * A branch keeps one open stock take at a time: it is what stops the same
 * stock being corrected twice. A schedule that comes due when the branch has
 * none opens one (and that one closes itself once every task is in and every
 * result decided). A schedule that comes due while one is open feeds it: its
 * products join as new tasks, less those already counted in it or already on
 * an open task, and the count's end date moves out to cover the new window.
 *
 * Every scope becomes a product list, split into tasks of the schedule's
 * task size (25 unless set) for the branch (not for a person): whoever opens
 * one first picks it up, so several people can count at once. Each task is a
 * Quick count limited to its list.
 *
 * A run is once per schedule per Lagos day (unique schedule + day), however
 * often the scheduler calls. Days the scheduler missed are not piled up: the
 * most recent missed occurrence runs once, late, marked as a catch-up, with
 * its window starting the day it actually runs.
 */
final class StockTakeSchedules
{
    /** How far back a missed occurrence is looked for. */
    private const CATCH_UP_DAYS = 400;

    /** Does this schedule come due on $day (Y-m-d, Lagos)? */
    public static function isDue(StockTakeSchedule $schedule, string $day): bool
    {
        $starts = $schedule->starts_on->toDateString();

        if ($day < $starts) {
            return false;
        }

        $date = CarbonImmutable::parse($day);

        return match ($schedule->frequency) {
            StockTakeSchedule::DAILY => true,
            StockTakeSchedule::WEEKLY => $date->dayOfWeekIso === (int) $schedule->weekday,
            // The 31st in a 30-day month is the 30th: the month's last day.
            StockTakeSchedule::MONTHLY => $date->day === min((int) $schedule->month_day, $date->daysInMonth),
            StockTakeSchedule::EVERY_N_DAYS => (int) $schedule->interval_days > 0
                && (int) CarbonImmutable::parse($starts)->diffInDays($date) % (int) $schedule->interval_days === 0,
            default => false,
        };
    }

    /**
     * The products a schedule counts at its branch.
     *
     * @return Collection<int, int>
     */
    public static function productsFor(StockTakeSchedule $schedule): Collection
    {
        $vendorId = (int) $schedule->vendor_id;
        $storeId = (int) $schedule->store_id;
        $ids = collect($schedule->scope_ids ?? [])->map(fn ($id) => (int) $id)->filter()->values();

        // What the branch has on a shelf map, any stock other than zero there
        // (below zero included), and every product whose home is this branch
        // even at zero: a zero-stock count is how stock with no record is found.
        $atBranch = fn () => StockTakeScope::mappedAt($storeId)
            ->merge(StockTakeScope::stockedQuery($vendorId, $storeId)->pluck('products.id')->map(fn ($id) => (int) $id))
            ->merge(Product::query()
                ->where('vendor_id', $vendorId)
                ->where('store_id', $storeId)
                ->where(fn ($query) => $query->where('status', '!=', 'archived')->orWhereNull('status'))
                ->pluck('id')
                ->map(fn ($id) => (int) $id));

        $found = match ($schedule->scope) {
            StockTakeSchedule::SCOPE_EVERYTHING => $atBranch(),
            StockTakeSchedule::SCOPE_PRODUCTS => $ids,
            StockTakeSchedule::SCOPE_AISLES => DB::table('aisle_products')
                ->join('aisles', 'aisles.id', '=', 'aisle_products.aisle_id')
                ->whereIn('aisles.id', $ids->all() ?: [0])
                ->where('aisles.store_id', $storeId)
                ->where('aisles.is_active', true)
                ->pluck('aisle_products.product_id')
                ->map(fn ($id) => (int) $id),
            // What the branch holds or has on a shelf, in those categories and
            // the sub-categories under them.
            StockTakeSchedule::SCOPE_CATEGORIES => Product::query()
                ->where('vendor_id', $vendorId)
                ->whereIn('category_id', self::categoriesFor($vendorId, $ids) ?: [0])
                ->whereIn('id', $atBranch()->all() ?: [0])
                ->pluck('id')
                ->map(fn ($id) => (int) $id),
            default => collect(),
        };

        // Only this shop's own countable goods, whatever the list says. An
        // archived product is counted only while the branch still holds stock
        // of it (other than zero): if it has stock it is physically there.
        return Product::query()
            ->where('vendor_id', $vendorId)
            ->whereNull('source_product_id')
            ->where(fn ($query) => $query->where('is_service', false)->orWhereNull('is_service'))
            ->where(fn ($query) => $query->where('status', '!=', 'archived')
                ->orWhereNull('status')
                ->orWhereExists(fn ($stock) => $stock->selectRaw('1')
                    ->from('product_store_stock')
                    ->whereColumn('product_store_stock.product_id', 'products.id')
                    ->where('product_store_stock.store_id', $storeId)
                    ->where('product_store_stock.quantity', '!=', 0)))
            ->whereIn('id', $found->unique()->values()->all() ?: [0])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values();
    }

    /**
     * The categories a schedule covers: the chosen ones and every sub-category
     * under them. A schedule saved before each shop had its own categories names
     * shared ones, so the shop's copies of those count too. The chosen ids stay
     * in the list for products that have not been moved to the copies yet.
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, int>
     */
    private static function categoriesFor(int $vendorId, Collection $ids): array
    {
        if ($ids->isEmpty()) {
            return [];
        }

        $copies = Category::forShop($vendorId)->whereIn('market_category_id', $ids->all())->pluck('id');
        $chosen = $ids->merge($copies)->unique();

        return $chosen
            ->merge(Category::forShop($vendorId)->whereIn('parent_id', $chosen->all())->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Run every schedule that is due today, after closing any scheduled count
     * that has finished. Returns how many schedules ran.
     */
    public function runDue(?string $day = null): int
    {
        $day ??= BusinessDate::today();
        $ran = 0;

        StockTake::query()->open()->whereNotNull('schedule_id')->get()->each(fn (StockTake $stockTake) => $this->closeIfFinished($stockTake));

        $schedules = StockTakeSchedule::query()
            ->active()
            ->with(['vendor', 'store', 'creator'])
            ->get();

        foreach ($schedules as $schedule) {
            $occurrence = self::dueOccurrence($schedule, $day);

            if ($occurrence !== null && $this->run($schedule, $occurrence, $day, $occurrence !== $day) !== null) {
                $ran++;
            }
        }

        return $ran;
    }

    /**
     * The occurrence to run today: today, if the schedule is due today;
     * otherwise the most recent missed one since it last ran (never before it
     * started, was set up, or was last edited or turned back on), or null. Only ever one: missed days do not pile up.
     */
    public static function dueOccurrence(StockTakeSchedule $schedule, string $today): ?string
    {
        if (! $schedule->vendor?->hasStockTake() || ! $schedule->store) {
            return null;
        }

        if (self::isDue($schedule, $today)) {
            return $today;
        }

        $lastRun = $schedule->runs()->max('run_on');
        $floor = collect([
            $schedule->starts_on->toDateString(),
            BusinessDate::of($schedule->created_at),
            $schedule->counts_from?->toDateString(),
            $lastRun ? CarbonImmutable::parse($lastRun)->addDay()->toDateString() : null,
        ])->filter()->max();

        $day = CarbonImmutable::parse($today)->subDay();

        for ($i = 0; $i < self::CATCH_UP_DAYS && $day->toDateString() >= $floor; $i++, $day = $day->subDay()) {
            if (self::isDue($schedule, $day->toDateString())) {
                return $day->toDateString();
            }
        }

        return null;
    }

    /**
     * Run one schedule for one occurrence ($day). Null when that occurrence
     * already ran. A catch-up runs late: its window starts $startsOn (today).
     */
    public function run(StockTakeSchedule $schedule, string $day, ?string $startsOn = null, bool $catchUp = false): ?StockTakeScheduleRun
    {
        $schedule->loadMissing(['store', 'creator']);
        $startsOn ??= $day;

        try {
            return DB::transaction(function () use ($schedule, $day, $startsOn, $catchUp) {
                $run = StockTakeScheduleRun::create([
                    'stock_take_schedule_id' => $schedule->id,
                    'run_on' => $day,
                    'is_catch_up' => $catchUp,
                ]);
                $late = $catchUp ? 'Catch-up for '.CarbonImmutable::parse($day)->format('D j M').', which was missed. ' : '';

                $open = StockTake::query()->where('store_id', $schedule->store_id)->open()->lockForUpdate()->first();

                if ($open && $open->schedule_id !== null) {
                    $this->closeIfFinished($open);
                    $open = $open->fresh()->isOpen() ? $open->fresh() : null;
                }

                $products = self::productsFor($schedule);
                $endsOn = CarbonImmutable::parse($startsOn)->addDays(max(1, (int) $schedule->window_days) - 1)->toDateString();

                if ($products->isEmpty()) {
                    $run->update(['stock_take_id' => $open?->id, 'note' => $late.'Nothing to count in this schedule\'s scope.']);

                    return $run;
                }

                $stockTake = $open ?? $this->openFor($schedule, $startsOn, $endsOn, $products);

                if ($open) {
                    $this->widen($open, $schedule, $products, $endsOn);
                }

                $toAdd = $products
                    ->diff(StockTakeScope::done($stockTake))
                    ->diff($this->onOpenTasks($stockTake))
                    ->values();

                $tasks = $this->makeTasks($schedule, $stockTake, $toAdd, $endsOn);

                $run->update([
                    'stock_take_id' => $stockTake->id,
                    'products_added' => $toAdd->count(),
                    'tasks_created' => $tasks->count(),
                    'note' => ($late.($toAdd->isEmpty() ? 'Everything in scope is already counted or being counted.' : '')) ?: null,
                ]);

                if ($tasks->isNotEmpty()) {
                    app(StockTakeTaskNotices::class)->created($stockTake, $tasks);
                }

                return $run;
            });
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * A count a schedule opened closes itself once nothing is left to do:
     * no count or recount still with anyone, nothing waiting for a decision,
     * and at least one task handed in.
     */
    /**
     * Count these products now, once (Data health's "Count these products").
     * The same as a schedule coming due, with no schedule behind it: the
     * branch's open count takes them in, or a new one-off count opens for
     * them (closed by hand, like any one-off), as tasks for the branch.
     *
     * @param  Collection<int, int>|array<int, int>  $productIds
     * @return array{stock_take: StockTake, products_added: int, tasks: Collection<int, StockTakeTask>}
     */
    public function countNow(\App\Models\Store $store, User $by, Collection|array $productIds, string $name, int $windowDays = 7): array
    {
        $products = collect($productIds)->map(fn ($id) => (int) $id)->unique()->values();
        $today = BusinessDate::today();
        $endsOn = CarbonImmutable::parse($today)->addDays(max(1, $windowDays) - 1)->toDateString();

        // Never saved: it carries the settings a scheduled run would read.
        $settings = new StockTakeSchedule([
            'vendor_id' => $store->vendor_id,
            'store_id' => $store->id,
            'name' => $name,
            'scope' => StockTakeSchedule::SCOPE_PRODUCTS,
            'window_days' => $windowDays,
            'task_size' => StockTakeSchedule::DEFAULT_TASK_SIZE,
            'high_value_first' => true,
            'created_by' => $by->id,
        ]);

        [$stockTake, $toAdd, $tasks] = DB::transaction(function () use ($store, $settings, $products, $today, $endsOn) {
            $open = StockTake::query()->where('store_id', $store->id)->open()->lockForUpdate()->first();
            $stockTake = $open ?? $this->openFor($settings, $today, $endsOn, $products);

            if ($open) {
                $this->widen($open, $settings, $products, $endsOn);
            }

            $toAdd = $products
                ->diff(StockTakeScope::done($stockTake))
                ->diff($this->onOpenTasks($stockTake))
                ->values();

            return [$stockTake, $toAdd, $this->makeTasks($settings, $stockTake, $toAdd, $endsOn)];
        });

        if ($tasks->isNotEmpty()) {
            app(StockTakeTaskNotices::class)->created($stockTake, $tasks);
        }

        return ['stock_take' => $stockTake->fresh(), 'products_added' => $toAdd->count(), 'tasks' => $tasks];
    }

    public function closeIfFinished(StockTake $stockTake): bool
    {
        if (! $stockTake->isOpen() || $stockTake->schedule_id === null) {
            return false;
        }

        $counts = $stockTake->tasks()->whereIn('type', [StockTakeTask::TYPE_COUNT, StockTakeTask::TYPE_RECOUNT]);

        $finished = ! (clone $counts)->open()->exists()
            && (clone $counts)->whereIn('status', StockTakeScope::HANDED_IN)->exists()
            && ! StockTakeResult::query()->where('stock_take_id', $stockTake->id)->pending()->exists();

        if (! $finished) {
            return false;
        }

        $stockTake->update(['status' => StockTake::STATUS_CLOSED, 'closed_by' => null, 'closed_at' => now()]);

        return true;
    }

    /** @param  Collection<int, int>  $products */
    private function openFor(StockTakeSchedule $schedule, string $day, string $endsOn, Collection $products): StockTake
    {
        return StockTake::create([
            'vendor_id' => $schedule->vendor_id,
            'store_id' => $schedule->store_id,
            'name' => mb_substr($schedule->name.' · '.CarbonImmutable::parse($day)->format('j M Y'), 0, 120),
            'start_date' => $day,
            'end_date' => $endsOn,
            'status' => StockTake::STATUS_ACTIVE,
            'scope_product_ids' => $schedule->scope === StockTakeSchedule::SCOPE_EVERYTHING ? null : $products->all(),
            'schedule_id' => $schedule->id,
            'created_by' => $schedule->created_by,
        ]);
    }

    /**
     * A schedule feeding an open count: the count's end moves out to cover
     * this window, and a list-scoped count takes in the new products (an
     * "everything" schedule makes it the whole branch).
     *
     * @param  Collection<int, int>  $products
     */
    private function widen(StockTake $stockTake, StockTakeSchedule $schedule, Collection $products, string $endsOn): void
    {
        $changes = [];

        if ($stockTake->end_date->toDateString() < $endsOn) {
            $changes['end_date'] = $endsOn;
        }

        if ($stockTake->scope_product_ids !== null && $stockTake->carried_product_ids === null) {
            $changes['scope_product_ids'] = $schedule->scope === StockTakeSchedule::SCOPE_EVERYTHING
                ? null
                : collect($stockTake->scope_product_ids)->map(fn ($id) => (int) $id)->merge($products)->unique()->values()->all();
        }

        if ($stockTake->status === StockTake::STATUS_DRAFT) {
            $changes['status'] = StockTake::STATUS_ACTIVE;
        }

        if ($changes !== []) {
            $stockTake->update($changes);
        }
    }

    /**
     * Products already waiting on an open task of this count: on a list, or
     * mapped to an aisle an open aisle count holds.
     *
     * @return Collection<int, int>
     */
    private function onOpenTasks(StockTake $stockTake): Collection
    {
        $open = $stockTake->tasks()->whereIn('type', [StockTakeTask::TYPE_COUNT, StockTakeTask::TYPE_RECOUNT])->open()->pluck('id');

        $listed = DB::table('stock_take_task_products')->whereIn('stock_take_task_id', $open)->pluck('product_id');

        $onAisles = DB::table('aisle_products')
            ->join('stock_take_task_aisles', 'stock_take_task_aisles.aisle_id', '=', 'aisle_products.aisle_id')
            ->whereIn('stock_take_task_aisles.stock_take_task_id', $open)
            ->pluck('aisle_products.product_id');

        return $listed->merge($onAisles)->map(fn ($id) => (int) $id)->unique()->values();
    }

    /**
     * The list, split into tasks for the branch, dearest first when asked.
     *
     * @param  Collection<int, int>  $products
     * @return Collection<int, StockTakeTask>
     */
    private function makeTasks(StockTakeSchedule $schedule, StockTake $stockTake, Collection $products, string $dueOn): Collection
    {
        if ($products->isEmpty()) {
            return collect();
        }

        $ordered = Product::query()
            ->whereIn('id', $products->all())
            ->when($schedule->high_value_first, fn ($query) => $query->orderByDesc('price'))
            ->orderBy('name')
            ->pluck('id');

        $day = CarbonImmutable::parse($stockTake->start_date)->format('j M');
        $chunks = $ordered->chunk(max(1, (int) ($schedule->task_size ?: StockTakeSchedule::DEFAULT_TASK_SIZE)))->values();

        return $chunks->map(function (Collection $chunk, int $i) use ($schedule, $stockTake, $dueOn, $day, $chunks) {
            $area = Aisle::create([
                'vendor_id' => $stockTake->vendor_id,
                'store_id' => $stockTake->store_id,
                'name' => mb_substr($schedule->name.' · '.$day.($chunks->count() > 1 ? ' · part '.($i + 1) : '').' · #'.$stockTake->id, 0, 80),
                'is_active' => true,
                'is_quick' => true,
                'sort_order' => 0,
            ]);

            $task = StockTakeTask::create([
                'vendor_id' => $stockTake->vendor_id,
                'store_id' => $stockTake->store_id,
                'stock_take_id' => $stockTake->id,
                'type' => StockTakeTask::TYPE_COUNT,
                'assigned_to' => null,
                'due_date' => $dueOn,
                'schedule_id' => $schedule->id,
                'order_by_value' => $schedule->high_value_first,
                'created_by' => $schedule->created_by,
            ]);

            $task->attachAisles([$area->id]);
            $task->products()->attach($chunk->values()->all());

            return $task;
        });
    }
}
