<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\StockTake\StockTakeMessages;
use Illuminate\Console\Command;

/**
 * Stock Take's WhatsApp reminders (Phase 5b): behind today's target (from
 * 17:00 Lagos), overdue, and counts waiting for a decision. Hourly from the
 * scheduler; each goes at most once per branch per type per Lagos day
 * (StockTakeMessages), so an hourly tick that mostly sends nothing is safe.
 */
class SendStockTakeRemindersCommand extends Command
{
    protected $signature = 'stock-take:send-reminders {--vendor= : Only this vendor id}';

    protected $description = 'Send Stock Take WhatsApp reminders that are due';

    public function handle(StockTakeMessages $messages): int
    {
        $sent = $messages->run(vendorId: $this->option('vendor') ? (int) $this->option('vendor') : null);

        foreach ($sent as $type => $count) {
            $this->line("{$type}: {$count} message(s)");
        }

        return self::SUCCESS;
    }
}
