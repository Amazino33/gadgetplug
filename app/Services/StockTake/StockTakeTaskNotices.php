<?php

declare(strict_types=1);

namespace App\Services\StockTake;

use App\Models\StockTake;
use App\Models\StockTakeTask;
use App\Support\Pos\BusinessDate;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;

/**
 * Telling people a count is waiting. In the panel (a database notification)
 * when tasks are created; the WhatsApp reminders are Phase 5b.
 */
final class StockTakeTaskNotices
{
    /** @param  Collection<int, StockTakeTask>  $tasks */
    public function created(StockTake $stockTake, Collection $tasks): void
    {
        $stockTake->loadMissing('store', 'vendor');
        $people = StockTakeStaff::countersAt($stockTake->store);

        if ($people->isEmpty()) {
            return;
        }

        $products = $tasks->sum(fn (StockTakeTask $task) => $task->products()->count());
        $due = $tasks->first()?->due_date;

        Notification::make()
            ->title("Stock count at {$stockTake->store->name}")
            ->body("{$products} product(s) to count"
                .($due ? ', by '.$due->format('D j M') : '')
                .'. Anyone at the branch can start it.')
            ->icon('heroicon-o-clipboard-document-check')
            ->actions([
                Action::make('start')
                    ->label('Start')
                    ->url(route('stock-take.index', ['vendor' => $stockTake->vendor->slug])),
            ])
            ->sendToDatabase($people);
    }
}
