<?php

declare(strict_types=1);

namespace App\Services\Export\PosSales;

use App\Support\Pos\PaymentLine;

/**
 * The Summary sheet's figures, gathered while the rest of the export streams.
 *
 * Every amount is added to its Lagos trading day and to the grand total at the
 * same moment, so the per-day blocks always add up to the total beneath them.
 * Tenders come from PosSale::paymentBreakdown(), the same lines the Payments
 * sheet lists, so the two sheets cannot disagree about a sale.
 *
 * The rules are the cash-up's: a voided sale took no money and is only counted
 * as voided; a refunded sale did take money, and its refund comes off as its
 * own event on the day it was paid back out.
 */
final class SalesSummary
{
    public const METHODS = [
        'cash'          => 'Cash',
        'card'          => 'Card',
        'bank_transfer' => 'Transfer',
        'debt'          => 'Credit (debt)',
    ];

    public const REFUND_METHODS = [
        'cash'          => 'Cash',
        'card'          => 'Card',
        'bank_transfer' => 'Transfer',
        'store_credit'  => 'Store credit',
    ];

    private const ALL = 'all';

    private const STATUSES = [
        'completed'      => 'Completed',
        'voided'         => 'Voided (left out of every total)',
        'refunded'       => 'Refunded in full',
        'partial_refund' => 'Partly refunded',
    ];

    /** @var array<string, array<string, mixed>> */
    private array $buckets = [];

    /** @param  list<PaymentLine>  $lines */
    public function addSale(
        string $day,
        int $hour,
        string $status,
        float $total,
        float $discount,
        array $lines,
        string $cashier,
        string $branch,
    ): void {
        // A status this sheet has no row for is still money taken, so it is
        // counted the way a completed sale is rather than dropped.
        $status = array_key_exists($status, self::STATUSES) ? $status : 'completed';

        $this->add($day, function (array &$b) use ($hour, $status, $total, $discount, $lines, $cashier, $branch) {
            $b['status'][$status][0]++;
            $b['status'][$status][1] += $total;

            if ($status === 'voided') {
                return;
            }

            if ($discount > 0.004) {
                $b['discounted'][0]++;
                $b['discounted'][1] += $total;
                $b['discounted'][2] += $discount;
            }

            foreach ($lines as $line) {
                $method = array_key_exists($line->method, self::METHODS) ? $line->method : 'cash';

                $b['methods'][$method] += $line->amount;
                $b['counts'][$method]++;
                $b['cashiers'][$cashier][$method] = ($b['cashiers'][$cashier][$method] ?? 0) + $line->amount;
                $b['branches'][$branch][$method] = ($b['branches'][$branch][$method] ?? 0) + $line->amount;
                $b['hourly'][$hour][$method] += $line->amount;

                if ($method === 'cash') {
                    $b['received'] += $line->received;
                    $b['change'] += $line->change;
                }
            }
        });
    }

    public function addRefund(string $day, string $method, float $amount): void
    {
        $this->add($day, function (array &$b) use ($method, $amount) {
            $b['refunds'][$method] = ($b['refunds'][$method] ?? 0) + $amount;
        });
    }

    public function addRepayment(string $day, string $method, float $amount): void
    {
        $this->add($day, function (array &$b) use ($method, $amount) {
            $b['repayments'][$method] = ($b['repayments'][$method] ?? 0) + $amount;
        });
    }

    /** @param  'expenses'|'till_expenses'|'other_expenses'|'corrections'  $kind */
    public function addCashOut(string $day, string $kind, float $amount): void
    {
        $this->add($day, function (array &$b) use ($kind, $amount) {
            $b[$kind] += $amount;
        });
    }

    public function addSubmission(string $day, float $accepted, float $notAccepted): void
    {
        $this->add($day, function (array &$b) use ($accepted, $notAccepted) {
            $b['submitted'] += $accepted;
            $b['submitted_unaccepted'] += $notAccepted;
        });
    }

    /** @return list<string> */
    public function days(): array
    {
        $days = array_values(array_filter(array_keys($this->buckets), fn ($d) => $d !== self::ALL));
        sort($days);

        return $days;
    }

    /**
     * Expected cash, by the formula on the sheet: cash kept on sales, plus cash
     * debt repayments, less cash refunds, less cash spent out of the till.
     */
    public function expectedCash(?string $day = null): float
    {
        return self::expectedFrom($this->bucket($day));
    }

    /** @return array<string, mixed> */
    public function bucket(?string $day = null): array
    {
        return $this->buckets[$day ?? self::ALL] ?? $this->emptyBucket();
    }

    /**
     * Write the header and one block per day, then the grand total.
     *
     * @param  list<array{0: string, 1: string}>  $header  [label, value]
     */
    public function writeTo(SpreadsheetSink $sink, string $key, array $header, bool $showExpected): void
    {
        $sink->row($key, ['Shop sales export'], bold: true);

        foreach ($header as [$label, $value]) {
            $sink->row($key, [$label, $value]);
        }

        $sink->blank($key);

        $days = $this->days();

        if ($days === []) {
            $sink->row($key, ['Nothing was sold, refunded, paid out or collected in this period.']);

            return;
        }

        foreach ($days as $day) {
            $this->writeBlock($sink, $key, 'Day: '.$day, $this->buckets[$day], $showExpected);
        }

        if (count($days) > 1) {
            $this->writeBlock($sink, $key, 'Grand total: '.$days[0].' to '.end($days), $this->buckets[self::ALL], $showExpected);
        }
    }

    private function writeBlock(SpreadsheetSink $sink, string $key, string $title, array $b, bool $showExpected): void
    {
        $M = SpreadsheetSink::MONEY;
        $T = SpreadsheetSink::TEXT;
        $I = SpreadsheetSink::INT;

        $sink->row($key, [$title], bold: true);

        // ── Tenders ─────────────────────────────────────────────────────────
        $sink->row($key, ['Payments by method (voided sales left out)', 'Count', 'Amount'], bold: true);
        $sink->row($key, ['Cash received', $b['counts']['cash'], $b['received']], [$T, $I, $M]);
        $sink->row($key, ['Change given', '', -$b['change']], [$T, $I, $M]);
        $sink->row($key, ['Cash kept (received − change)', '', $b['methods']['cash']], [$T, $I, $M], bold: true);

        foreach (['card', 'bank_transfer', 'debt'] as $method) {
            $sink->row($key, [self::METHODS[$method], $b['counts'][$method], $b['methods'][$method]], [$T, $I, $M]);
        }

        $sink->row($key, ['Total taken (split sales counted by their parts)', '', array_sum($b['methods'])], [$T, $I, $M], bold: true);
        $sink->blank($key);

        // ── Who and where ───────────────────────────────────────────────────
        foreach (['cashiers' => 'By cashier', 'branches' => 'By branch'] as $group => $label) {
            $sink->row($key, [$label, ...array_values(self::METHODS), 'Total'], bold: true);

            ksort($b[$group]);

            foreach ($b[$group] as $name => $amounts) {
                $values = array_map(fn ($m) => $amounts[$m] ?? 0, array_keys(self::METHODS));
                $sink->row($key, [$name, ...$values, array_sum($values)], [$T, $M, $M, $M, $M, $M]);
            }

            $sink->blank($key);
        }

        // ── Status and discounts ────────────────────────────────────────────
        $sink->row($key, ['Sales by status', 'Count', 'Value'], bold: true);

        foreach (self::STATUSES as $status => $label) {
            [$count, $value] = $b['status'][$status];
            $sink->row($key, [$label, $count, $value], [$T, $I, $M], highlight: $status !== 'completed' && $count > 0);
        }

        $sink->row($key, ['Discounted sales', $b['discounted'][0], $b['discounted'][1]], [$T, $I, $M], highlight: $b['discounted'][0] > 0);
        $sink->row($key, ['Total discount given', '', $b['discounted'][2]], [$T, $I, $M]);
        $sink->blank($key);

        // ── Money in and out besides sales ──────────────────────────────────
        $sink->row($key, ['Debt repayments received', '', 'Amount'], bold: true);

        foreach (['cash', 'card', 'bank_transfer'] as $method) {
            $sink->row($key, [self::METHODS[$method], '', $b['repayments'][$method] ?? 0], [$T, $T, $M]);
        }

        $sink->blank($key);
        $sink->row($key, ['Refunds paid out (on the day paid)', '', 'Amount'], bold: true);

        foreach (self::REFUND_METHODS as $method => $label) {
            $sink->row($key, [$label, '', $b['refunds'][$method] ?? 0], [$T, $T, $M]);
        }

        $sink->blank($key);
        $sink->row($key, ['Cash out', '', 'Amount'], bold: true);
        $sink->row($key, ['Expenses paid from a till (posted, branch set)', '', $b['expenses']], [$T, $T, $M]);
        $sink->row($key, ['Till expenses logged on Cash handovers', '', $b['till_expenses']], [$T, $T, $M]);
        $sink->row($key, ['Other expenses (no branch or not posted; not taken off cash)', '', $b['other_expenses']], [$T, $T, $M]);
        $sink->row($key, ['Cash-up corrections (listed on Cash Out; not taken off cash)', '', $b['corrections']], [$T, $T, $M]);
        $sink->row($key, ['Cash handed over (accepted)', '', $b['submitted']], [$T, $T, $M]);
        $sink->row($key, ['Cash handed over but disputed / not accepted', '', $b['submitted_unaccepted']], [$T, $T, $M], highlight: $b['submitted_unaccepted'] > 0.004);
        $sink->blank($key);

        if ($showExpected) {
            $expected = self::expectedFrom($b);

            $sink->row($key, ['Expected cash = cash kept + cash debt repayments − cash refunds − cash expenses', '', $expected], [$T, $T, $M], bold: true);
            $sink->row($key, ['Cash handed over (accepted)', '', $b['submitted']], [$T, $T, $M]);
            $sink->row($key, ['Expected cash not yet handed over', '', round($expected - $b['submitted'], 2)], [$T, $T, $M], bold: true);
        } else {
            $sink->row($key, ['Expected cash: not worked out, because a payment method or status filter is on. Export with both set to All to see it.']);
        }

        $sink->blank($key);

        // ── By the hour ─────────────────────────────────────────────────────
        $sink->row($key, ['Hourly (Lagos time, voided left out)', ...array_values(self::METHODS), 'Total'], bold: true);

        foreach ($b['hourly'] as $hour => $amounts) {
            $values = array_map(fn ($m) => $amounts[$m], array_keys(self::METHODS));
            $sink->row($key, [sprintf('%02d:00–%02d:59', $hour, $hour), ...$values, array_sum($values)], [$T, $M, $M, $M, $M, $M]);
        }

        $sink->blank($key);
        $sink->blank($key);
    }

    private static function expectedFrom(array $b): float
    {
        return round(
            $b['methods']['cash']
            + ($b['repayments']['cash'] ?? 0)
            - ($b['refunds']['cash'] ?? 0)
            - $b['expenses']
            - $b['till_expenses'],
            2,
        );
    }

    private function add(string $day, callable $apply): void
    {
        foreach ([$day, self::ALL] as $key) {
            $this->buckets[$key] ??= $this->emptyBucket();
            $apply($this->buckets[$key]);
        }
    }

    private function emptyBucket(): array
    {
        $methods = array_fill_keys(array_keys(self::METHODS), 0.0);

        return [
            'methods'              => $methods,
            'counts'               => array_fill_keys(array_keys(self::METHODS), 0),
            'received'             => 0.0,
            'change'               => 0.0,
            'cashiers'             => [],
            'branches'             => [],
            'status'               => array_fill_keys(array_keys(self::STATUSES), [0, 0.0]),
            'discounted'           => [0, 0.0, 0.0],
            'refunds'              => [],
            'repayments'           => [],
            'expenses'             => 0.0,
            'till_expenses'        => 0.0,
            'other_expenses'       => 0.0,
            'corrections'          => 0.0,
            'submitted'            => 0.0,
            'submitted_unaccepted' => 0.0,
            'hourly'               => array_fill(0, 24, $methods),
        ];
    }
}
