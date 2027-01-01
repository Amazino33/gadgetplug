<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PosCustomerLedgerEntry;
use App\Models\PosSale;
use App\Support\Pos\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Lists sales whose recorded time is far from when the server received them.
 *
 * Read-only unless --fix is given. Before tills corrected their clocks against the
 * server's, a till's sale time was whatever the shop PC said, so a PC with the
 * wrong time or timezone filed its sales under the wrong hour, and near
 * midnight under the wrong day.
 *
 * completed_at is the time the till recorded; created_at is when the row reached
 * the server. Every till sale is queued and uploaded within seconds when
 * online, so the two normally agree. A gap means one of:
 *
 * - Ahead: recorded after it arrived, which cannot happen on a correct clock.
 *   The PC's clock was fast.
 * - Behind: recorded well before it arrived. Either the till was offline and
 *   uploaded later, which is legitimate, or the PC's clock was slow. A whole
 *   number of hours, repeated across one cashier's sales, points at a
 *   timezone setting rather than an outage.
 *
 * Grouped by branch and cashier, the nearest thing to a device a sale records.
 *
 * --fix corrects only the ahead sales, after asking, and writes a restore file
 * of every value it changes before changing any.
 */
class AuditSaleTimesCommand extends Command
{
    protected $signature = 'pos:audit-sale-times
                            {--since= : First trading day to check, YYYY-MM-DD (default: every sale)}
                            {--vendor= : Only this vendor id}
                            {--minutes=30 : Smallest gap reported, in minutes}
                            {--details : Also list every flagged sale}
                            {--fix : Move sales recorded ahead of their arrival to the time they arrived, after confirming}';

    protected $description = 'List sales whose recorded time differs from when the server received them, and optionally correct the ones recorded ahead';

    /** How close to a whole number of hours a gap must be to look like a timezone error. */
    private const WHOLE_HOUR_TOLERANCE_MINUTES = 5;

    public function handle(): int
    {
        $minutes = max(1, (int) $this->option('minutes'));
        $vendorId = $this->option('vendor') ? (int) $this->option('vendor') : null;
        $since = $this->option('since');
        $gap = $this->gapSql();

        $this->info(sprintf(
            'Sales whose recorded time is more than %d minutes from when they reached the server%s.%s',
            $minutes,
            $since ? " (trading days from {$since})" : '',
            $this->option('fix') ? '' : ' Nothing is changed.',
        ));

        $sales = PosSale::query()
            ->with('vendor:id,name', 'store:id,name', 'cashier:id,name')
            ->whereNotNull('completed_at')
            ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
            ->when($since, fn ($q) => $q->where('completed_at', '>=', BusinessDate::boundsFor($since)[0]))
            ->whereRaw("ABS({$gap}) > ?", [$minutes * 60])
            ->select(['id', 'reference', 'vendor_id', 'store_id', 'cashier_id', 'status', 'total', 'completed_at', 'created_at', 'client_recorded_at'])
            ->selectRaw("{$gap} as gap_seconds")
            ->orderBy('vendor_id')->orderBy('store_id')->orderBy('cashier_id')->orderBy('completed_at')
            ->get();

        if ($sales->isEmpty()) {
            $this->info('Nothing found. Every sale was recorded within '.$minutes.' minutes of reaching the server.');

            return self::SUCCESS;
        }

        $groups = $sales->groupBy(fn (PosSale $s) => "{$s->vendor_id}|{$s->store_id}|{$s->cashier_id}");

        $this->table(
            ['Vendor', 'Branch', 'Cashier', 'Sales', 'Ahead', 'Behind', 'Whole hours', 'Typical gap', 'First', 'Last'],
            $groups->map(fn (Collection $rows) => $this->summarise($rows))->values()->all(),
        );

        if ($this->option('details')) {
            $this->table(
                ['Reference', 'Vendor', 'Branch', 'Cashier', 'Status', 'Recorded (Lagos)', 'Reached server (Lagos)', 'Gap', 'Till clock said'],
                $sales->map(fn (PosSale $s) => [
                    $s->reference,
                    $s->vendor?->name ?? "#{$s->vendor_id}",
                    $s->store?->name ?? '—',
                    $s->cashier?->name ?? "#{$s->cashier_id}",
                    $s->status,
                    $this->lagos($s->completed_at),
                    $this->lagos($s->created_at),
                    $this->duration((int) $s->gap_seconds),
                    $this->lagos($s->client_recorded_at),
                ])->all(),
            );
        }

        $this->line('Ahead: recorded after it reached the server, so that PC\'s clock was fast.');
        $this->line('Behind: recorded before it reached the server. Either it waited offline (fine) or that PC\'s clock was slow.');
        $this->line('Whole hours: gaps within '.self::WHOLE_HOUR_TOLERANCE_MINUTES.' minutes of a whole number of hours, the usual sign of a wrong timezone.');
        if ($this->option('fix')) {
            return $this->repair($sales->filter(fn (PosSale $s) => (int) $s->gap_seconds > 0)->values());
        }

        $this->info($sales->count().' sale(s) in '.$groups->count().' group(s). Nothing has been changed.');

        return self::SUCCESS;
    }

    /**
     * Moves each ahead sale to the moment it reached the server.
     *
     * Only ahead sales. A sale cannot be rung after the server received it, so
     * for those the arrival time is the truest time there is: seconds after the
     * sale, on a till that was online. A behind sale may simply have waited
     * offline, and its recorded time may well be right, so it is left alone.
     *
     * A credit sale's charge copied the sale's day, so it is redated with it.
     * The ledger refuses edits through its model so that amounts cannot be
     * quietly changed; this changes only the date, and writes to the table
     * directly for that reason. Every original value goes into a restore file
     * before anything is touched.
     *
     * @param  Collection<int, PosSale>  $ahead
     */
    private function repair(Collection $ahead): int
    {
        if ($ahead->isEmpty()) {
            $this->info('No sale is recorded ahead of when it reached the server, so there is nothing to correct.');

            return self::SUCCESS;
        }

        $this->warn($ahead->count().' sale(s) recorded ahead of when they reached the server will be moved to the time they arrived. Sales recorded behind are left as they are.');

        if (! $this->confirm('Take a full database backup first. Correct these sales now?')) {
            $this->info('Nothing has been changed.');

            return self::SUCCESS;
        }

        $ids = $ahead->pluck('id')->all();

        $sales = DB::table('pos_sales')->whereIn('id', $ids)->get(['id', 'completed_at', 'created_at']);

        $charges = DB::table('pos_customer_ledger_entries')
            ->where('source_type', (new PosSale)->getMorphClass())
            ->whereIn('source_id', $ids)
            ->where('direction', PosCustomerLedgerEntry::DIRECTION_CHARGE)
            ->get(['id', 'source_id', 'occurred_at']);

        $this->info('Restore file written: '.$this->writeRestoreFile($sales, $charges));

        DB::transaction(function () use ($ids, $sales, $charges) {
            DB::table('pos_sales')->whereIn('id', $ids)->update(['completed_at' => DB::raw('created_at')]);

            $arrived = $sales->keyBy('id');

            foreach ($charges as $charge) {
                DB::table('pos_customer_ledger_entries')
                    ->where('id', $charge->id)
                    ->update(['occurred_at' => BusinessDate::of($arrived[$charge->source_id]->created_at)]);
            }
        });

        $this->info($sales->count().' sale(s) and '.$charges->count().' credit charge(s) corrected.');
        $this->line('End of Day counts already taken were measured against the old times. Run pos:audit-cash-ups to see whether any need attention.');

        return self::SUCCESS;
    }

    /**
     * SQL that puts back every value the repair is about to change.
     *
     * Written, and its path printed, before any update runs, so a repair that
     * goes wrong can be undone exactly by running this file.
     */
    private function writeRestoreFile(Collection $sales, Collection $charges): string
    {
        $pdo = DB::connection()->getPdo();
        $lines = ['-- Restores what pos:audit-sale-times --fix changed at '.now()->toDateTimeString().' (UTC).'];

        foreach ($sales as $sale) {
            $lines[] = sprintf('UPDATE pos_sales SET completed_at = %s WHERE id = %d;', $pdo->quote((string) $sale->completed_at), $sale->id);
        }

        foreach ($charges as $charge) {
            $lines[] = sprintf('UPDATE pos_customer_ledger_entries SET occurred_at = %s WHERE id = %d;', $pdo->quote((string) $charge->occurred_at), $charge->id);
        }

        $directory = storage_path('app/backups');
        File::ensureDirectoryExists($directory);

        $path = $directory.'/sale-times-'.now()->format('Ymd-His').'.sql';
        File::put($path, implode(PHP_EOL, $lines).PHP_EOL);

        return $path;
    }

    /**
     * Seconds from arrival to the recorded time: positive when the till said a
     * later time than the server received it.
     */
    private function gapSql(): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? 'CAST(ROUND((julianday(completed_at) - julianday(created_at)) * 86400) AS INTEGER)'
            : 'TIMESTAMPDIFF(SECOND, created_at, completed_at)';
    }

    /** @param Collection<int, PosSale> $rows */
    private function summarise(Collection $rows): array
    {
        $first = $rows->first();
        $gaps = $rows->map(fn (PosSale $s) => (int) $s->gap_seconds)->sort()->values();

        return [
            $first->vendor?->name ?? "#{$first->vendor_id}",
            $first->store?->name ?? '—',
            $first->cashier?->name ?? "#{$first->cashier_id}",
            $rows->count(),
            $gaps->filter(fn (int $g) => $g > 0)->count(),
            $gaps->filter(fn (int $g) => $g < 0)->count(),
            $gaps->filter(fn (int $g) => $this->isWholeHours($g))->count(),
            $this->duration((int) $gaps->get(intdiv($gaps->count(), 2))),
            $this->lagos($first->completed_at),
            $this->lagos($rows->last()->completed_at),
        ];
    }

    private function isWholeHours(int $seconds): bool
    {
        $minutes = abs($seconds) / 60;
        $off = abs($minutes - round($minutes / 60) * 60);

        return $minutes >= 60 - self::WHOLE_HOUR_TOLERANCE_MINUTES
            && $off <= self::WHOLE_HOUR_TOLERANCE_MINUTES;
    }

    /** "+1h 02m ahead", "-3d 4h behind". */
    private function duration(int $seconds): string
    {
        $abs = abs($seconds);
        $days = intdiv($abs, 86400);
        $hours = intdiv($abs % 86400, 3600);
        $minutes = intdiv($abs % 3600, 60);

        $text = $days > 0
            ? sprintf('%dd %dh', $days, $hours)
            : sprintf('%dh %02dm', $hours, $minutes);

        return ($seconds >= 0 ? '+' : '-').$text.($seconds >= 0 ? ' ahead' : ' behind');
    }

    private function lagos($at): string
    {
        return $at ? CarbonImmutable::parse($at)->setTimezone(config('reporting.timezone', 'Africa/Lagos'))->format('d M Y H:i') : '—';
    }
}
