<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Vendor;
use App\Services\Inventory\PackCostRepair;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Corrects costs where a pack price was saved as the cost of one piece, and
 * every sale costed from them. See PackCostRepair for the rules.
 *
 * Shows the plan and changes nothing unless --apply is given. Every run, plan
 * or apply, also writes the full list (with the old figures, so it is the
 * record to put anything back from) to storage/app/pack-cost-fixes/.
 */
class FixPackCostsCommand extends Command
{
    protected $signature = 'stock:fix-pack-costs
        {--vendor= : The shop (vendor id). Required}
        {--product=* : Only these product ids}
        {--min-ratio=2 : A cost per piece must be at least this many times its selling price to be corrected}
        {--set=* : Use this cost for a batch instead of the guess, as BATCH_ID=COST (e.g. --set=812=500)}
        {--skip=* : Leave this batch id alone}
        {--use-cost-price : A batch or sale dearer than the piece sells for takes the cost price the product shows now, when that is below the selling price}
        {--apply : Make the changes. Without it, only the plan is shown}
        {--force : With --apply, do not ask to confirm}';

    protected $description = 'Find pack prices saved as a cost per piece, and correct them and the sales costed from them';

    public function handle(): int
    {
        $vendor = Vendor::find((int) $this->option('vendor'));

        if ($vendor === null) {
            $this->error('Give the shop with --vendor=ID.');

            return self::FAILURE;
        }

        $overrides = [];
        foreach ((array) $this->option('set') as $pair) {
            if (! preg_match('/^(\d+)=(\d+(?:\.\d+)?)$/', trim((string) $pair), $m)) {
                $this->error("--set={$pair} should look like BATCH_ID=COST, e.g. --set=812=500");

                return self::FAILURE;
            }
            $overrides[(int) $m[1]] = (float) $m[2];
        }

        $repair = new PackCostRepair(
            vendorId: $vendor->id,
            minRatio: max(1.0, (float) $this->option('min-ratio')),
            productIds: array_map('intval', (array) $this->option('product')),
            overrides: $overrides,
            skipLayers: array_map('intval', (array) $this->option('skip')),
            useCostPrice: (bool) $this->option('use-cost-price'),
        );

        $apply = (bool) $this->option('apply');
        $plans = $repair->plan();
        $this->info(sprintf('%s — %d product(s) to look at.%s', $vendor->name, count($plans), $apply ? '' : ' Plan only: nothing is changed.'));

        if ($plans === []) {
            return self::SUCCESS;
        }

        foreach ($plans as $plan) {
            $this->printPlan($plan);
        }

        $totals = $this->totals($plans);
        $this->newLine();
        $this->info(sprintf(
            'All together: %d batch(es), %d cost price(s), %d stock movement(s), %d sale line(s). Sales cost ₦%s → ₦%s, profit ₦%s → ₦%s.',
            $totals['layers'], $totals['costs'], $totals['movements'], $totals['lines'],
            number_format($totals['cost_before'], 2), number_format($totals['cost_after'], 2),
            number_format($totals['profit_before'], 2), number_format($totals['profit_after'], 2),
        ));

        if (! $apply) {
            $this->line('Saved to '.$this->saveCsv($vendor->id, $plans, 'plan'));
            $this->line('Check the list. Fix any guess with --set=BATCH_ID=COST or leave a batch with --skip=BATCH_ID, then run again with --apply.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Make these changes?', false)) {
            $this->warn('Nothing changed.');

            return self::SUCCESS;
        }

        // Planned again under each product's lock, so a sale made since the
        // plan above is costed too.
        $done = [];
        foreach ($plans as $plan) {
            $done[] = $repair->applyProduct($plan['product_id']);
        }

        $this->info('Done. Saved with the old figures to '.$this->saveCsv($vendor->id, $done, 'applied'));

        return self::SUCCESS;
    }

    private function printPlan(array $plan): void
    {
        $money = fn (float $v) => '₦'.number_format($v, 2);

        $this->newLine();
        $this->line(sprintf('<options=bold>%s</> (#%d, one sells for %s)', $plan['product'], $plan['product_id'], $money($plan['price'])));

        foreach ($plan['layers'] as $l) {
            $this->line(sprintf(
                '  Batch #%d  %s · %s · %s · %s received, %s left:  %s → <fg=green>%s</> (%s)',
                $l['layer_id'], $l['store'], $l['source'], substr($l['received_at'], 0, 10),
                $this->qty($l['received']), $this->qty($l['left']), $money($l['old']), $money($l['new']), $l['pack'],
            ));
        }

        foreach ($plan['unsure'] as $l) {
            $this->line(sprintf(
                '  <fg=yellow>Check by hand</> batch #%d  %s · %s · %s: %s each — %s. Use --set=%d=COST to correct it.',
                $l['layer_id'], $l['store'], $l['source'], substr($l['received_at'], 0, 10), $money($l['old']), $l['reason'], $l['layer_id'],
            ));
        }

        if ($plan['product_cost'] !== null) {
            $c = $plan['product_cost'];
            $this->line(sprintf('  Cost price: %s → <fg=green>%s</> (%s)', $money($c['old']), $money($c['new']), $c['pack']));
        }

        foreach ($plan['stores'] as $s) {
            $this->line(sprintf('  %s: %d stock movement(s) replayed — %s', $s['store'], $s['movements'], $s['matched'] ? 'matched the record' : '<fg=yellow>did not match the record</>'));
        }

        if ($plan['lines'] !== []) {
            $before = collect($plan['lines'])->sum('old');
            $after = collect($plan['lines'])->sum('new');
            $net = collect($plan['lines'])->sum('net_total');
            $this->line(sprintf(
                '  %d sale line(s): cost %s → %s, profit %s → <fg=green>%s</>',
                count($plan['lines']), $money($before), $money($after), $money($net - $before), $money($net - $after),
            ));
        }

        if ($plan['orders'] !== []) {
            $this->line(sprintf('  %d online order line(s) re-costed', count($plan['orders'])));
        }

        if ($plan['pickings'] !== []) {
            $this->line(sprintf('  %d picker line(s) re-costed', count($plan['pickings'])));
        }

        foreach ($plan['notes'] as $note) {
            $this->line('  <fg=yellow>Note:</> '.$note);
        }
    }

    private function totals(array $plans): array
    {
        $lines = collect($plans)->flatMap(fn ($p) => $p['lines']);

        return [
            'layers' => collect($plans)->sum(fn ($p) => count($p['layers'])),
            'costs' => collect($plans)->filter(fn ($p) => $p['product_cost'] !== null)->count(),
            'movements' => collect($plans)->sum(fn ($p) => count($p['movements'])),
            'lines' => $lines->count(),
            'cost_before' => (float) $lines->sum('old'),
            'cost_after' => (float) $lines->sum('new'),
            'profit_before' => (float) $lines->sum(fn ($l) => $l['net_total'] - $l['old']),
            'profit_after' => (float) $lines->sum(fn ($l) => $l['net_total'] - $l['new']),
        ];
    }

    private function saveCsv(int $vendorId, array $plans, string $kind): string
    {
        $rows = [['what', 'product_id', 'product', 'id', 'reference / branch', 'detail', 'old', 'new']];

        foreach ($plans as $p) {
            foreach ($p['layers'] as $l) {
                $rows[] = ['batch', $p['product_id'], $p['product'], $l['layer_id'], $l['store'], $l['source'].' · '.$l['pack'], $l['old'], $l['new']];
            }
            foreach ($p['unsure'] as $l) {
                $rows[] = ['batch: check by hand', $p['product_id'], $p['product'], $l['layer_id'], $l['store'], $l['reason'], $l['old'], ''];
            }
            if ($p['product_cost'] !== null) {
                $rows[] = ['cost price', $p['product_id'], $p['product'], $p['product_id'], '', $p['product_cost']['pack'], $p['product_cost']['old'], $p['product_cost']['new']];
            }
            foreach ($p['movements'] as $m) {
                $rows[] = ['stock movement', $p['product_id'], $p['product'], $m['ledger_id'], $m['reference'], $m['type'].' × '.$m['quantity'], $m['old'], $m['new']];
            }
            foreach ($p['lines'] as $l) {
                $rows[] = ['sale line cost', $p['product_id'], $p['product'], $l['item_id'], $l['reference'], $l['how'].' · sold for '.$l['net_total'], $l['old'], $l['new']];
            }
            foreach ($p['orders'] as $o) {
                $rows[] = ['order line cost', $p['product_id'], $p['product'], $o['order_item_id'], $o['reference'], 'changed by', $o['old'], round($o['old'] + $o['delta'], 2)];
            }
            foreach ($p['pickings'] as $k) {
                $rows[] = ['picker line cost each', $p['product_id'], $p['product'], $k['picking_item_id'], $k['reference'], '', $k['old'], $k['new']];
            }
            foreach ($p['notes'] as $n) {
                $rows[] = ['note', $p['product_id'], $p['product'], '', '', $n, '', ''];
            }
        }

        $out = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($out, $row);
        }
        rewind($out);

        $path = sprintf('pack-cost-fixes/vendor-%d-%s-%s.csv', $vendorId, now()->format('Ymd-His'), $kind);
        Storage::disk('local')->put($path, stream_get_contents($out));
        fclose($out);

        return Storage::disk('local')->path($path);
    }

    private function qty(float $q): string
    {
        return rtrim(rtrim(number_format($q, 1), '0'), '.');
    }
}
