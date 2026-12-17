<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\StockTake\StockTakeSchedules;
use Illuminate\Console\Command;

/**
 * Runs the count schedules due today (Lagos), once each, and closes scheduled
 * counts that have finished. Hourly from the scheduler: each schedule runs
 * once a day however often this is called (StockTakeSchedules::run).
 */
class RunStockTakeSchedulesCommand extends Command
{
    protected $signature = 'stock-take:run-schedules {--day= : A Lagos day (Y-m-d) to run for, instead of today}';

    protected $description = 'Make the counts that branch count schedules call for today';

    public function handle(StockTakeSchedules $schedules): int
    {
        $ran = $schedules->runDue($this->option('day') ?: null);

        $this->info("{$ran} schedule(s) ran.");

        return self::SUCCESS;
    }
}
