<?php

declare(strict_types=1);

namespace App\Services\Reporting\SalesProfit;

use Carbon\Carbon;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Sales & Profit tab on screen, as a CSV or Excel file: the same filters,
 * every row (not just the page showing), and a totals row at the bottom.
 * Cost and profit columns are left out for anyone not allowed to see them.
 */
final class SalesProfitExport
{
    public function __construct(
        private readonly SalesProfitReport $report,
        private readonly bool $seesCost,
        private readonly bool $seesProfit,
    ) {}

    /**
     * @param  array{status?: ?string, sort?: string, dir?: string, loss_only?: bool}  $options
     */
    public function download(string $tab, string $format, string $baseName, array $options = []): StreamedResponse
    {
        [$header, $rows, $totals] = $this->table($tab, $options);
        $format = $format === 'xlsx' ? 'xlsx' : 'csv';
        $file = $baseName.'.'.$format;

        return response()->streamDownload(function () use ($format, $header, $rows, $totals) {
            if ($format === 'xlsx') {
                $writer = new XlsxWriter();
                $writer->openToFile('php://output');
                $writer->addRow(Row::fromValues($header));
                foreach ($rows as $row) {
                    $writer->addRow(Row::fromValues($row));
                }
                if ($totals !== null) {
                    $writer->addRow(Row::fromValues($totals));
                }
                $writer->close();

                return;
            }

            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // Excel reads ₦ and names right with a BOM.
            fputcsv($out, $header);
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            if ($totals !== null) {
                fputcsv($out, $totals);
            }
            fclose($out);
        }, $file, [
            'Content-Type' => $format === 'xlsx'
                ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                : 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array{0: list<string>, 1: list<list<mixed>>, 2: ?list<mixed>}
     */
    public function table(string $tab, array $options = []): array
    {
        return match ($tab) {
            'sales'         => $this->sales($options),
            'price_check'   => $this->priceCheck(),
            'price_changes' => $this->priceChanges(),
            default         => $this->products($options),
        };
    }

    private function products(array $options): array
    {
        $rows = $this->report->productsQuery($options['status'] ?? null, $options['sort'] ?? 'profit', $options['dir'] ?? 'asc')->get();

        $header = ['Product', 'Unit', 'Qty sold', 'Avg selling price'];
        if ($this->seesCost) {
            $header[] = 'Avg unit cost';
        }
        $header[] = 'Sales ₦';
        if ($this->seesCost) {
            $header[] = 'Cost ₦';
        }
        if ($this->seesProfit) {
            array_push($header, 'Profit ₦', 'Margin %', 'Status');
        }

        $body = $rows->map(function ($r) {
            $line = [$r->product, $r->unit_name, self::num($r->qty), self::money($r->avg_price)];
            if ($this->seesCost) {
                $line[] = self::money($r->avg_cost);
            }
            $line[] = self::money($r->sales);
            if ($this->seesCost) {
                $line[] = self::money($r->cost);
            }
            if ($this->seesProfit) {
                array_push($line, self::money($r->profit), $r->margin !== null ? round((float) $r->margin, 1) : null, self::statusLabel($r->status));
            }

            return $line;
        })->all();

        $totals = ['TOTAL', '', self::num($rows->sum('qty')), ''];
        if ($this->seesCost) {
            $totals[] = '';
        }
        $totals[] = self::money($rows->sum('sales'));
        if ($this->seesCost) {
            $totals[] = self::money($rows->sum('cost'));
        }
        if ($this->seesProfit) {
            $costed = (float) $rows->sum('costed_sales');
            array_push($totals, self::money($rows->sum('profit')), $costed > 0 ? round($rows->sum('profit') / $costed * 100, 1) : null, '');
        }

        return [$header, $body, $totals];
    }

    private function sales(array $options): array
    {
        $rows = $this->report->salesQuery((bool) ($options['loss_only'] ?? false), $options['sort'] ?? 'sold_at', $options['dir'] ?? 'desc')->get();
        $names = SalesProfitReport::cashierNames($rows);

        $header = ['Receipt', 'Channel', 'Time', 'Cashier', 'Items', 'Total ₦'];
        if ($this->seesCost) {
            $header[] = 'Cost ₦';
        }
        if ($this->seesProfit) {
            array_push($header, 'Profit ₦', 'Loss lines');
        }

        $body = $rows->map(function ($r) use ($names) {
            $line = [
                $r->receipt,
                SalesProfitFilters::CHANNELS[$r->channel] ?? $r->channel,
                self::localTime($r->sold_at),
                $names[$r->cashier_id] ?? ($r->channel === 'online' ? 'Online' : ''),
                (int) $r->items,
                self::money($r->total),
            ];
            if ($this->seesCost) {
                $line[] = self::money($r->cost);
            }
            if ($this->seesProfit) {
                array_push($line, self::money($r->profit), (int) $r->loss_lines);
            }

            return $line;
        })->all();

        $totals = ['TOTAL', '', '', '', (int) $rows->sum('items'), self::money($rows->sum('total'))];
        if ($this->seesCost) {
            $totals[] = self::money($rows->sum('cost'));
        }
        if ($this->seesProfit) {
            array_push($totals, self::money($rows->sum('profit')), (int) $rows->sum('loss_lines'));
        }

        return [$header, $body, $totals];
    }

    private function priceCheck(): array
    {
        $rows = $this->report->priceCheck();

        $header = ['Product', 'Unit', 'Price type', 'Cost ₦', 'Price ₦', 'Difference ₦', 'Status', 'Last purchase'];
        $body = $rows->map(fn (array $r) => [
            $r['product'], $r['unit'], $r['price_type'], $r['cost'], $r['price'], $r['difference'],
            $r['status'] === 'no_cost' ? 'No cost' : 'Below cost',
            $r['last_purchase'] ? self::localTime($r['last_purchase'], 'd M Y') : '',
        ])->all();

        return [$header, $body, null];
    }

    private function priceChanges(): array
    {
        $rows = $this->report->priceChangesQuery()->get();
        $flags = $this->report->unchangedAfterCostRise($rows);

        $header = ['When', 'Product', 'Unit'];
        if ($this->seesCost) {
            array_push($header, 'Old cost ₦', 'New cost ₦');
        }
        array_push($header, 'Old price ₦', 'New price ₦', 'Old wholesale ₦', 'New wholesale ₦', 'Changed by', 'Source', 'Reference', 'Not repriced since');

        $body = $rows->map(function ($h) use ($flags) {
            $line = [self::localTime($h->changed_at), $h->product?->name, $h->unit_name];
            if ($this->seesCost) {
                array_push($line, $h->old_cost, $h->new_cost);
            }
            array_push(
                $line,
                $h->old_price, $h->new_price, $h->old_wholesale_price, $h->new_wholesale_price,
                $h->user?->name, $h->source, $h->reference,
                $this->seesCost ? implode(', ', $flags[$h->id] ?? []) : '',
            );

            return $line;
        })->all();

        return [$header, $body, null];
    }

    public static function statusLabel(?string $status): string
    {
        return match ($status) {
            'loss'    => 'Loss',
            'low'     => 'Low margin',
            'no_cost' => 'No cost',
            default   => 'OK',
        };
    }

    private static function money(mixed $value): ?float
    {
        return $value === null ? null : round((float) $value, 2);
    }

    private static function num(mixed $value): float|int
    {
        $n = round((float) $value, 3);

        return floor($n) == $n ? (int) $n : $n;
    }

    private static function localTime(mixed $value, string $format = 'd M Y H:i'): string
    {
        return $value ? Carbon::parse($value, 'UTC')->setTimezone(config('reporting.timezone', 'Africa/Lagos'))->format($format) : '';
    }
}
