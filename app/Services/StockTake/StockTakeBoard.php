<?php

declare(strict_types=1);

namespace App\Services\StockTake;

use App\Models\StockTake;
use App\Models\StockTakeTask;
use App\Models\StockTakeResult;
use App\Models\StockTakeUnknownItem;
use App\Models\User;
use App\Support\Quantity;
use App\Support\Visibility;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything the Stock Take app (the manager's screen) shows, as plain data:
 * the header figures, and every result with what it needs to be decided.
 *
 * Built in a handful of queries for the whole stock take (not several a row),
 * so the app loads in one go and then works without waiting.
 *
 * Money (₦ values, totals) is included only for those who may see cost, as on
 * every other screen.
 */
final class StockTakeBoard
{
    public function __construct(private readonly User $user) {}

    public static function for(User $user): self
    {
        return new self($user);
    }

    /** The figures at the top, and how many are in each list. */
    public function overview(StockTake $stockTake): array
    {
        $p = StockTakeScope::progress($stockTake);
        $money = $this->money($stockTake);

        $counts = StockTakeResult::query()
            ->where('stock_take_id', $stockTake->id)
            ->selectRaw('status, needs_recount, count(*) as n, sum(case when recheck_needed_at is not null then 1 else 0 end) as recheck')
            ->groupBy('status', 'needs_recount')
            ->get();

        $count = fn (string $status, ?bool $recount = null) => (int) $counts
            ->filter(fn ($c) => $c->status === $status && ($recount === null || (bool) $c->needs_recount === $recount))
            ->sum('n');

        return [
            'id'        => $stockTake->id,
            'reference' => $stockTake->reference,
            'name'      => $stockTake->name,
            'status'    => $stockTake->status,
            'isOpen'    => $stockTake->isOpen(),
            'storeName' => $stockTake->store?->name,
            'startDate' => $stockTake->start_date?->toDateString(),
            'endDate'   => $stockTake->end_date?->toDateString(),
            'progress'  => [
                'inScope'   => $p['in_scope'],
                'counted'   => $p['counted'],
                'approved'  => $p['approved'],
                'remaining' => $p['remaining'],
                'percent'   => $p['percent'],
                'offMap'    => $p['counted_off_map'],
            ],
            'counts' => [
                'decide'     => $count(StockTakeResult::STATUS_PENDING),
                'recount'    => $count(StockTakeResult::STATUS_PENDING, true),
                'recounting' => $count(StockTakeResult::STATUS_SENT_TO_RECOUNT),
                'approved'   => $count(StockTakeResult::STATUS_APPROVED),
                'rejected'   => $count(StockTakeResult::STATUS_REJECTED),
                'recheck'    => (int) $counts->sum('recheck'),
                'unknown'    => StockTakeUnknownItem::query()
                    ->where('vendor_id', $stockTake->vendor_id)
                    ->where('store_id', $stockTake->store_id)
                    ->open()
                    ->count(),
                'notCounted' => $p['remaining'],
                'openTasks'  => $stockTake->tasks()
                    ->whereIn('type', [\App\Models\StockTakeTask::TYPE_COUNT, \App\Models\StockTakeTask::TYPE_RECOUNT])
                    ->open()
                    ->count(),
            ],
            'money' => $money ? $this->totals($stockTake) : null,
            'canCarryOver' => ! $stockTake->isOpen() && $p['remaining'] > 0,
        ];
    }

    /**
     * Every result of the stock take, biggest problem first.
     *
     * Read as plain rows with the names joined in, not as models: a
     * supermarket's stock take has thousands, and building a model (and its
     * relations) for each one was most of the wait.
     *
     * @param  array<int, int>|null  $ids  only these (after a decision)
     * @return list<array<string, mixed>>
     */
    public function rows(StockTake $stockTake, ?array $ids = null): array
    {
        $base = fn () => DB::table('stock_take_results as r')
            ->where('r.stock_take_id', $stockTake->id)
            ->leftJoin('products as p', 'p.id', '=', 'r.product_id')
            ->leftJoin('stock_take_tasks as t', 't.id', '=', 'r.stock_take_task_id')
            ->leftJoin('users as cu', 'cu.id', '=', 't.assigned_to')
            ->leftJoin('users as au', 'au.id', '=', 'r.approved_by')
            ->leftJoin('stock_take_tasks as rt', 'rt.id', '=', 'r.recount_task_id')
            ->select([
                'r.id', 'r.product_id', 'r.stock_take_task_id', 'r.status', 'r.needs_recount', 'r.recount_of_id',
                'r.recheck_needed_at', 'r.counted_at', 'r.total_counted_base', 'r.damaged_qty_base', 'r.expired_qty_base',
                'r.system_qty_at_count', 'r.applied_system_qty', 'r.variance_qty', 'r.applied_adjustment_qty', 'r.unit_cost', 'r.decided_own_count',
                'p.name as product_name', 'p.base_unit', 'cu.name as counter_name', 'au.name as approver_name', 'rt.status as recount_task_status',
            ]);

        $results = $base()->when($ids !== null, fn ($q) => $q->whereIn('r.id', $ids))->get();

        if ($results->isEmpty()) {
            return [];
        }

        // The other count of each recount pair, wherever it is.
        $byId = $results->keyBy('id');
        $pairIds = $results->pluck('recount_of_id')->filter()
            ->merge(DB::table('stock_take_results')->where('stock_take_id', $stockTake->id)->whereIn('recount_of_id', $results->pluck('id'))->pluck('id'))
            ->reject(fn ($id) => $byId->has($id))
            ->unique()->values();
        $all = $pairIds->isEmpty() ? $byId : $byId->union($base()->whereIn('r.id', $pairIds)->get()->keyBy('id'));
        $recountOf = $all->filter(fn ($r) => $r->recount_of_id)->mapWithKeys(fn ($r) => [$r->recount_of_id => $r]);

        // Every entry behind them, in one query: aisles, packs, flags, who counted.
        $entries = DB::table('stock_take_entries')
            ->whereIn('stock_take_task_id', $all->pluck('stock_take_task_id')->unique()->values())
            ->whereIn('product_id', $all->pluck('product_id')->unique()->values())
            ->get(['stock_take_task_id', 'product_id', 'aisle_id', 'entry_breakdown', 'is_unlisted', 'is_not_on_shelf', 'counted_by'])
            ->groupBy(fn ($e) => $e->stock_take_task_id . ':' . $e->product_id);

        $aisles = DB::table('aisles')->where('store_id', $stockTake->store_id)->get(['id', 'code', 'name'])
            ->mapWithKeys(fn ($a) => [$a->id => $a->code ? "{$a->code} · {$a->name}" : $a->name]);

        $money = $this->money($stockTake);
        $manage = StockTakeAccess::canManage($this->user, (int) $stockTake->vendor_id, (int) $stockTake->store_id);
        // The owner may decide a count they made (with a note) and anything
        // above the shop's "needs the owner" amount; the platform admin only
        // watches.
        $owner = StockTakeAccess::isOwner($this->user, (int) $stockTake->vendor_id);
        $viewOnly = StockTakeAccess::viewOnly($this->user, (int) $stockTake->vendor_id);
        $ownerAbove = $stockTake->vendor?->stock_take_owner_above;
        $me = (int) $this->user->id;

        $countedByMe = function ($r) use ($entries, $all, $recountOf, $me) {
            $tasks = array_filter([
                $r->stock_take_task_id,
                $r->recount_of_id ? $all->get($r->recount_of_id)?->stock_take_task_id : null,
                $recountOf->get($r->id)?->stock_take_task_id,
            ]);

            foreach ($tasks as $task) {
                foreach ($entries->get($task . ':' . $r->product_id) ?? [] as $e) {
                    if ((int) $e->counted_by === $me) {
                        return true;
                    }
                }
            }

            return false;
        };

        return $results
            ->map(function ($r) use ($entries, $aisles, $all, $recountOf, $money, $manage, $owner, $viewOnly, $ownerAbove, $countedByMe) {
                $mine = $entries->get($r->stock_take_task_id . ':' . $r->product_id) ?? collect();
                $other = $r->recount_of_id ? $all->get($r->recount_of_id) : $recountOf->get($r->id);
                $mineCounted = $countedByMe($r);

                $open = $r->status === StockTakeResult::STATUS_PENDING
                    || ($r->status === StockTakeResult::STATUS_SENT_TO_RECOUNT && $r->recount_task_status !== null
                        && ! in_array($r->recount_task_status, StockTakeTask::OPEN_STATUSES, true));
                $worth = $r->unit_cost === null ? null
                    : round((abs((float) $r->variance_qty) + (float) $r->damaged_qty_base + (float) $r->expired_qty_base) * (float) $r->unit_cost, 2);
                $ownersCall = $ownerAbove !== null && $worth !== null && $worth > (float) $ownerAbove;
                $whyNot = match (true) {
                    ! $manage => null,
                    $viewOnly => StockTakeAccess::VIEW_ONLY,
                    $mineCounted && ! $owner => 'You counted this, so someone else decides it.',
                    $ownersCall && ! $owner => 'Worth more than ₦'.number_format((float) $ownerAbove, 2).': the owner decides this one.',
                    default => null,
                };
                $canDecide = $open && $manage && $whyNot === null;
                $gap = $r->applied_adjustment_qty ?? $r->variance_qty;

                return [
                    'id'         => (int) $r->id,
                    'product'    => $r->product_name ?? 'Deleted product',
                    'productId'  => (int) $r->product_id,
                    'unit'       => strtolower($r->base_unit ?: 'piece'),
                    'aisles'     => $mine->pluck('aisle_id')->filter()->unique()->map(fn ($id) => $aisles[$id] ?? null)->filter()->values()->all(),
                    'counter'    => $r->counter_name,
                    'countedAt'  => $r->counted_at ? str_replace(' ', 'T', $r->counted_at) . 'Z' : null,
                    'counted'    => (float) $r->total_counted_base,
                    'breakdown'  => $this->breakdown($mine),
                    'damaged'    => (float) $r->damaged_qty_base,
                    'expired'    => (float) $r->expired_qty_base,
                    'books'      => (float) ($r->applied_system_qty ?? $r->system_qty_at_count),
                    'gap'        => (float) $gap,
                    'value'      => $money ? $this->value($r) : null,
                    'status'     => $r->status,
                    'needsRecount' => (bool) $r->needs_recount,
                    'isRecount'  => $r->recount_of_id !== null,
                    'recheck'    => $r->recheck_needed_at !== null,
                    'flags'      => array_values(array_filter([
                        // Only while it is waiting: once decided, it no longer matters.
                        $r->needs_recount && $r->status === StockTakeResult::STATUS_PENDING ? 'Recount needed' : null,
                        $r->recount_of_id ? 'Recount' : null,
                        $mine->contains(fn ($e) => (bool) $e->is_unlisted) ? 'Not on aisle list' : null,
                        $mine->contains(fn ($e) => (bool) $e->is_not_on_shelf) ? 'Not on shelf' : null,
                        $r->recheck_needed_at !== null ? 'Late till sale — not yet corrected' : null,
                    ])),
                    'pair'       => $other ? [
                        'label'   => $r->recount_of_id ? 'Original count' : 'Recount',
                        'counter' => $other->counter_name,
                        'counted' => (float) $other->total_counted_base,
                        'books'   => (float) $other->system_qty_at_count,
                        'gap'     => (float) $other->variance_qty,
                        'value'   => $money ? $this->value($other) : null,
                    ] : null,
                    'approver'   => $r->approver_name,
                    'canDecide'  => $canDecide,
                    'needsNote'  => $canDecide && $mineCounted,
                    'canRecount' => $r->status === StockTakeResult::STATUS_PENDING && $manage && ! $viewOnly,
                    'whyNot'     => $whyNot,
                    'ownCount'   => (bool) ($r->decided_own_count ?? false),
                    'countedByMe' => $mineCounted,
                ];
            })
            ->sort(function ($a, $b) {
                return [abs((float) ($b['value'] ?? 0)), abs($b['gap']), $b['id']] <=> [abs((float) ($a['value'] ?? 0)), abs($a['gap']), $a['id']];
            })
            ->values()
            ->all();
    }

    /** The current ₦ figure of a plain row: as applied once approved, as found before. */
    private function value(object $r): ?float
    {
        if ($r->unit_cost === null) {
            return null;
        }

        return round((float) ($r->applied_adjustment_qty ?? $r->variance_qty) * (float) $r->unit_cost, 2);
    }

    /** "3 Crate + 5 Piece", when it was counted in more than one unit. */
    private function breakdown(Collection $entries): ?string
    {
        $lines = $entries
            ->flatMap(fn ($e) => is_string($e->entry_breakdown) ? (json_decode($e->entry_breakdown, true) ?? []) : ($e->entry_breakdown ?? []))
            ->groupBy('unit')
            ->map(fn ($group, $unit) => Quantity::format(Quantity::add(...$group->pluck('qty')->all())) . " {$unit}");

        return $lines->count() > 1 ? $lines->implode(' + ') : null;
    }

    /** ₦ waiting and approved, short and over. */
    private function totals(StockTake $stockTake): array
    {
        // Plain rows, not models: thousands of them on a big count.
        $rows = DB::table('stock_take_results')
            ->where('stock_take_id', $stockTake->id)
            ->whereIn('status', [StockTakeResult::STATUS_PENDING, StockTakeResult::STATUS_APPROVED])
            ->whereNotNull('unit_cost')
            ->get(['status', 'unit_cost', 'variance_qty', 'applied_adjustment_qty']);

        $sum = function (string $status) use ($rows) {
            $short = 0.0;
            $over = 0.0;

            foreach ($rows as $r) {
                if ($r->status !== $status) {
                    continue;
                }
                $v = $this->value($r);
                $v < 0 ? $short += $v : $over += $v;
            }

            return ['short' => round(abs($short), 2), 'over' => round($over, 2)];
        };

        return [
            'waiting'  => $sum(StockTakeResult::STATUS_PENDING),
            'approved' => $sum(StockTakeResult::STATUS_APPROVED),
        ];
    }

    /** ₦ figures are cost-derived: for those allowed to see cost prices. */
    private function money(StockTake $stockTake): bool
    {
        return $stockTake->vendor !== null && Visibility::cost($this->user, $stockTake->vendor);
    }
}
