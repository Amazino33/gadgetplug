<?php

declare(strict_types=1);

namespace App\Services\StockTake;

use App\Models\StockTake;
use App\Models\StockTakeEntry;
use App\Models\StockTakeTask;
use App\Support\Pos\BusinessDate;
use Carbon\CarbonImmutable;

/**
 * The daily target for an open stock take: what is left at the start of
 * today, spread over the days left in its window (today included), rounded
 * up. "X of Y done today" is how many products got their first count today
 * against that.
 *
 * A product counts as done from its first entry in any task of the stock
 * take that was not cancelled (not only once handed in), so the number moves
 * as people count.
 *
 *   status  on_track  done today ≥ today's target, or nothing left
 *           behind    today's target not reached yet
 *           overdue   past the end date with products still to count
 */
final class StockTakeTarget
{
    /**
     * @return array{in_scope: int, remaining: int, done_today: int, target_today: int, days_left: int, status: string, ends_on: string}
     */
    public static function for(StockTake $stockTake, ?string $today = null): array
    {
        $today ??= BusinessDate::today();
        $scope = StockTakeScope::inScope($stockTake)->flip();

        [$from] = BusinessDate::boundsFor($today);

        $first = StockTakeEntry::query()
            ->whereIn('stock_take_task_id', StockTakeTask::query()
                ->select('id')
                ->where('stock_take_id', $stockTake->id)
                ->whereIn('type', [StockTakeTask::TYPE_COUNT, StockTakeTask::TYPE_RECOUNT])
                ->where('status', '!=', StockTakeTask::STATUS_CANCELLED))
            ->groupBy('product_id')
            ->selectRaw('product_id, MIN(counted_at) as first_at')
            ->pluck('first_at', 'product_id')
            ->filter(fn ($at, $productId) => $scope->has((int) $productId));

        $counted = $first->count();
        $doneToday = $first->filter(fn ($at) => CarbonImmutable::parse($at, 'UTC')->greaterThanOrEqualTo($from))->count();

        $remaining = max(0, $scope->count() - $counted);
        $endsOn = $stockTake->end_date->toDateString();
        $daysLeft = $today > $endsOn ? 0 : (int) CarbonImmutable::parse($today)->diffInDays(CarbonImmutable::parse($endsOn)) + 1;

        $startOfToday = $remaining + $doneToday;
        $target = $daysLeft > 0 ? (int) ceil($startOfToday / $daysLeft) : $startOfToday;

        $status = match (true) {
            $remaining === 0 => 'on_track',
            $daysLeft === 0 => 'overdue',
            $doneToday >= $target => 'on_track',
            default => 'behind',
        };

        return [
            'in_scope' => $scope->count(),
            'remaining' => $remaining,
            'done_today' => $doneToday,
            'target_today' => $target,
            'days_left' => $daysLeft,
            'status' => $status,
            'ends_on' => $endsOn,
        ];
    }
}
