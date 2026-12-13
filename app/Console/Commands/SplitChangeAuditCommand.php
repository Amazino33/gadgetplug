<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\FinancialLedgerEntry;
use App\Models\PosSale;
use App\Models\PosSalePayment;
use App\Support\Pos\BusinessDate;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * READ-ONLY. Lists past split sales whose revenue posting took the change off
 * more than once.
 *
 * Before 2026-12-13, RecognizePosSaleRevenueAction took the sale's full change
 * off EVERY cash leg of a split sale. A sale with two or more cash legs and
 * change given therefore posted less cash revenue than came in. The posting is
 * fixed going forward; entries already in the ledger are not edited or
 * re-posted. This command measures what is there, so the owner can decide
 * whether to post correcting entries. It writes nothing.
 *
 * Measured against the ledger itself (what was actually posted), not a
 * re-derivation of the old formula: what matters is the books as they stand.
 */
class SplitChangeAuditCommand extends Command
{
    protected $signature = 'pos:split-change-audit
        {--vendor= : Only this vendor id}
        {--list : Print every affected sale, not just the totals}';

    protected $description = 'READ-ONLY: list past split sales whose cash revenue was understated by double-subtracted change';

    public function handle(): int
    {
        $this->line('Read-only: nothing is written.');

        $candidates = $this->affected();

        // Nothing posted at all is a different problem (no financial account,
        // or the posting failed and was logged) — not this bug. Counted apart
        // so it is not mistaken for double-subtracted change.
        $unposted = $candidates->filter(fn (array $row) => $row['posted'] <= 0.009);
        $rows = $candidates
            ->filter(fn (array $row) => $row['posted'] > 0.009 && $row['understated'] > 0.009)
            ->values();

        if ($unposted->isNotEmpty()) {
            $this->warn("{$unposted->count()} split sale(s) with two cash legs have no cash revenue posted at all; not caused by this bug, so not counted below.");
        }

        if ($rows->isEmpty()) {
            $this->info('No affected split sales found.');

            return self::SUCCESS;
        }

        $days = $rows->pluck('day')->sort()->values();

        $this->table(
            ['Affected sales', 'Cash revenue understated (N)', 'From (Lagos)', 'To (Lagos)'],
            [[
                $rows->count(),
                number_format($rows->sum('understated'), 2),
                $days->first(),
                $days->last(),
            ]],
        );

        $this->table(
            ['Vendor id', 'Sales', 'Understated (N)'],
            $rows->groupBy('vendor_id')
                ->map(fn (Collection $group, $vendorId) => [
                    $vendorId,
                    $group->count(),
                    number_format($group->sum('understated'), 2),
                ])
                ->values()
                ->all(),
        );

        if ($this->option('list')) {
            $this->table(
                ['Sale', 'Ref', 'Vendor', 'Store', 'Day', 'Cash legs', 'Change', 'Posted', 'Should be', 'Understated'],
                $rows->map(fn (array $row) => [
                    $row['sale_id'], $row['reference'], $row['vendor_id'], $row['store_id'] ?? '-', $row['day'],
                    $row['cash_legs'], number_format($row['change'], 2), number_format($row['posted'], 2),
                    number_format($row['should_be'], 2), number_format($row['understated'], 2),
                ])->all(),
            );
        }

        return self::SUCCESS;
    }

    /**
     * Non-voided split sales with change and two or more cash legs, with what
     * was posted to the ledger for their cash legs and what should have been
     * (the cash legs minus the change, taken off once). A voided sale's entries
     * were reversed in full, so it nets to nothing and is left out.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function affected(): Collection
    {
        $paymentClass = (new PosSalePayment)->getMorphClass();

        return PosSale::query()
            ->where('payment_method', 'split')
            ->where('status', '!=', 'voided')
            ->where('change_given', '>', 0)
            ->when($this->option('vendor'), fn ($query, $vendorId) => $query->where('vendor_id', (int) $vendorId))
            ->whereIn('id', PosSalePayment::query()
                ->where('method', 'cash')
                ->groupBy('pos_sale_id')
                ->havingRaw('COUNT(*) >= 2')
                ->select('pos_sale_id'))
            ->with(['payments' => fn ($query) => $query->where('method', 'cash')])
            ->orderBy('id')
            ->get()
            ->map(function (PosSale $sale) use ($paymentClass) {
                $legs = $sale->payments;
                $cashIn = (float) $legs->sum('amount');
                $change = (float) $sale->change_given;
                $shouldBe = round($cashIn - min($change, $cashIn), 2);

                $posted = round((float) FinancialLedgerEntry::query()
                    ->where('source_type', $paymentClass)
                    ->whereIn('source_id', $legs->pluck('id'))
                    ->where('direction', 'in')
                    ->sum('amount'), 2);

                return [
                    'sale_id' => $sale->id,
                    'reference' => $sale->reference,
                    'vendor_id' => $sale->vendor_id,
                    'store_id' => $sale->store_id,
                    'day' => BusinessDate::of($sale->completed_at ?? $sale->created_at),
                    'cash_legs' => $legs->count(),
                    'change' => $change,
                    'posted' => $posted,
                    'should_be' => $shouldBe,
                    'understated' => round($shouldBe - $posted, 2),
                ];
            })
            ->values();
    }
}
