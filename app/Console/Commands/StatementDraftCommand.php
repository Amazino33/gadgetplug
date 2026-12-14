<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Store;
use App\Services\Statements\MonthlyStatementBuilder;
use App\Services\Statements\StatementPeriod;
use App\Support\Quantity;
use Illuminate\Console\Command;

/**
 * READ-ONLY. Prints a branch's monthly statement draft — the same figures the
 * Monthly Statement page shows — for checking a statement from the terminal.
 * Writes nothing.
 */
class StatementDraftCommand extends Command
{
    protected $signature = 'statement:draft
        {store : Store id}
        {--month= : YYYY-MM (default: last month)}
        {--from= : Custom range start, YYYY-MM-DD}
        {--to= : Custom range end, YYYY-MM-DD}
        {--json : Print the whole draft as JSON}';

    protected $description = 'READ-ONLY: print a branch\'s monthly statement draft';

    public function handle(MonthlyStatementBuilder $builder): int
    {
        $store = Store::with('vendor:id,name')->find((int) $this->argument('store'));

        if (! $store) {
            $this->error('No such store.');

            return self::FAILURE;
        }

        $period = $this->option('from') && $this->option('to')
            ? StatementPeriod::custom((string) $this->option('from'), (string) $this->option('to'))
            : StatementPeriod::month((string) ($this->option('month') ?: \App\Support\Pos\BusinessDate::now()->startOfMonth()->subDay()->format('Y-m')));

        $s = $builder->build($store, $period);

        if ($this->option('json')) {
            $this->line(json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $m = fn ($v) => ((float) $v < 0 ? '-N' : 'N').number_format(abs((float) $v), 2);
        $sum = $s['summary'];

        $this->info("{$s['meta']['store']['name']} ({$s['meta']['vendor']['name']}) — {$s['meta']['period']['label']}");
        $this->line('Read-only draft. '.($s['meta']['period_complete'] ? '' : 'Period not over yet.'));

        $this->table(['Summary', 'Amount'], [
            ['Shop sales ('.$sum['sales']['shop_sales'].')', $m($sum['sales']['shop_takings'])],
            ['Revenue before VAT (shop + online)', $m($sum['profit']['revenue'])],
            ['Cost of goods sold', $m($sum['profit']['cogs'])],
            ['Gross profit', $m($sum['profit']['gross_profit'])],
            ['Spent from the till', $m($sum['profit']['till_expenses'])],
            ['Net after till spending', $m($sum['profit']['net'])],
            ['Cash should be handed over', $m($sum['cash']['expected'])],
            ['Cash confirmed handed over', $m($sum['cash']['confirmed'])],
            ['Recorded, waiting to be confirmed', $m($sum['cash']['pending_confirmation'])],
            ['Unexplained cash shortage', $m($sum['cash']['true_shortage'])],
            ['Copied from the cash book ('.$sum['cash']['book']['entries'].', '.$sum['cash']['book']['pending'].' awaiting owner)', $m($sum['cash']['book']['total'])],
            ['Days where expected / handed over / confirmed disagree', (string) $sum['cash']['days_disagreeing']],
            ['Debt repaid in cash outside the till', $m($sum['cash']['repaid_outside_till_total'])],
            ['New credit / repaid', $m($sum['debt']['new_credit']).' / '.$m($sum['debt']['repaid'])],
            ['Customers owe at period end', $m($sum['debt']['outstanding'])],
            ['Closing stock ('.Quantity::format($sum['stock']['closing_units']).' units)', $m($sum['stock']['closing_value'])],
        ]);

        $flags = $s['red_flags'];
        $this->table(['Red flag', 'Count', 'Amount'], [
            ['Voids and returns', $flags['reversals']['count'], $m($flags['reversals']['total'])],
            ['Sold below cost', $flags['below_cost']['count'], $m($flags['below_cost']['total'])],
            ['Synced over an hour late', $flags['late_syncs']['count'], $m($flags['late_syncs']['total'])],
            ['Stock adjusted by hand', $flags['manual_adjustments']['count'], Quantity::format($flags['manual_adjustments']['units']).' units'],
            ['Old Inventory Count corrections', $flags['legacy_count_adjustments']['count'], $flags['legacy_count_adjustments']['approved_by_nobody'].' approved by nobody'],
            ['Picker part-payments not counted', $flags['unfinished_picker_payments']['count'], $m($flags['unfinished_picker_payments']['total'])],
        ]);

        $this->line('Data health:');
        foreach ($s['health'] as $check) {
            $this->line(sprintf('  [%s] %s', strtoupper($check['severity']), $check['label']));
        }

        return self::SUCCESS;
    }
}
