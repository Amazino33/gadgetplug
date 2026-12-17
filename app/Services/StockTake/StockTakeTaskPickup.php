<?php

declare(strict_types=1);

namespace App\Services\StockTake;

use App\Models\StockTakeTask;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * A task for the branch becomes the task of whoever opens it first. One
 * conditional update, so two phones opening it at the same moment cannot both
 * take it: the second finds it already someone's.
 */
final class StockTakeTaskPickup
{
    /** @throws AuthorizationException */
    public function claim(User $user, StockTakeTask $task): StockTakeTask
    {
        if (! StockTakeAccess::canPickUp($user, $task)) {
            throw new AuthorizationException('This task is not open for you.');
        }

        $taken = StockTakeTask::query()
            ->whereKey($task->id)
            ->whereNull('assigned_to')
            ->update(['assigned_to' => $user->id, 'updated_at' => now()]);

        $fresh = $task->fresh();

        if ($taken === 0 && (int) $fresh->assigned_to !== (int) $user->id) {
            throw new AuthorizationException(($fresh->assignee?->name ?? 'Someone').' has already picked this up.');
        }

        return $fresh;
    }
}
