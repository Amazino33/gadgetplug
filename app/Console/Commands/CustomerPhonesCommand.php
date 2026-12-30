<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Customers\CustomerPhoneBackfill;
use Illuminate\Console\Command;

/**
 * Reports customer phones that need attention, and with --fix normalises them
 * and adds the one-customer-per-number index once nothing clashes.
 *
 * Never merges two customers: see CustomerPhoneBackfill for why.
 */
class CustomerPhonesCommand extends Command
{
    protected $signature = 'customers:phones
        {--vendor= : Only report this vendor id}
        {--fix : Normalise phones and add the unique index if nothing clashes}';

    protected $description = 'Report duplicate and unreadable customer phone numbers, and normalise them';

    public function handle(CustomerPhoneBackfill $backfill): int
    {
        if ($this->option('fix')) {
            $report = $backfill->apply();
            $this->info("Normalised {$report['changes']->count()} phone number(s).");
        } else {
            $report = $backfill->scan($this->option('vendor') ? (int) $this->option('vendor') : null);
            $this->line("{$report['changes']->count()} phone number(s) would be rewritten into the standard form.");
        }

        if ($report['duplicates']->isNotEmpty()) {
            $this->newLine();
            $this->warn('Shared by more than one customer — merge or correct these in the Customers screen:');
            $this->table(
                ['Vendor', 'Phone', 'Customers (id: name, as stored)'],
                $report['duplicates']->map(fn ($d) => [
                    $d['vendor_id'],
                    $d['phone'],
                    $d['customers']->map(fn ($c) => "#{$c['id']}: {$c['name']} ({$c['from']})")->implode("\n"),
                ])->all(),
            );
        }

        if ($report['unreadable']->isNotEmpty()) {
            $this->newLine();
            $this->warn('Not a phone number we can read — left as entered:');
            $this->table(
                ['Vendor', 'Customer', 'Phone'],
                $report['unreadable']->map(fn ($u) => [$u['vendor_id'], "#{$u['id']}: {$u['name']}", $u['phone']])->all(),
            );
        }

        $this->newLine();

        if ($backfill->hasUniqueIndex()) {
            $this->info('One customer per phone number is enforced.');
        } else {
            $this->warn('One customer per phone number is NOT enforced yet'
                .($report['duplicates']->isEmpty() ? ' — run with --fix.' : ' — resolve the clashes above, then run with --fix.'));
        }

        return self::SUCCESS;
    }
}
