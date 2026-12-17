<?php

declare(strict_types=1);

namespace App\Services\StockTake;

use App\Models\StockTake;
use App\Models\StockTakeTask;
use App\Models\User;
use App\Models\Vendor;
use App\Support\RequestMemo;

/**
 * What count is waiting for this person in this shop, for the banner on every
 * panel page and the menu badge: their own open count tasks, and branch tasks
 * nobody has picked up at branches where they count.
 *
 * Read on every page, so once per request, and nothing at all for a shop
 * without Stock Take.
 */
final class StockTakePending
{
    /**
     * @return array{tasks: int, started: bool, stock_take: StockTake, target: array<string, mixed>}|null
     */
    public static function for(User $user, Vendor $vendor): ?array
    {
        if (! $vendor->hasStockTake()) {
            return null;
        }

        return RequestMemo::get()->remember("stock-take-pending:{$vendor->id}:{$user->id}", function () use ($user, $vendor) {
            $tasks = StockTakeTask::query()
                ->where('vendor_id', $vendor->id)
                ->whereIn('type', [StockTakeTask::TYPE_COUNT, StockTakeTask::TYPE_RECOUNT])
                ->open()
                ->where(fn ($query) => $query->where('assigned_to', $user->id)->orWhereNull('assigned_to'))
                ->with('stockTake.store')
                ->orderByRaw('due_date IS NULL, due_date')
                ->orderBy('id')
                ->get()
                ->filter(fn (StockTakeTask $task) => $task->stockTake !== null && ($task->isForStore()
                    ? StockTakeAccess::canPickUp($user, $task)
                    : StockTakeAccess::canWorkOn($user, $task)));

            if ($tasks->isEmpty()) {
                return null;
            }

            $first = $tasks->first();

            return [
                'tasks' => $tasks->count(),
                'started' => $tasks->contains(fn (StockTakeTask $task) => $task->status === StockTakeTask::STATUS_IN_PROGRESS),
                'stock_take' => $first->stockTake,
                'target' => StockTakeTarget::for($first->stockTake),
            ];
        });
    }
}
