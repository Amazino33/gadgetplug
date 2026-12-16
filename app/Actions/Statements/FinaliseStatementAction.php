<?php

declare(strict_types=1);

namespace App\Actions\Statements;

use App\Models\FinalisedStatement;
use App\Models\Store;
use App\Models\User;
use App\Services\Statements\MonthlyStatementBuilder;
use App\Services\Statements\StatementAccess;
use App\Services\Statements\StatementPeriod;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Freeze the statement as it stands now.
 *
 * Allowed while provisional: the reasons are in the payload and the watermark
 * stays on that copy. Finalising again adds the next version; the one before
 * is stamped replaced and otherwise left exactly as it was.
 */
final class FinaliseStatementAction
{
    public function __construct(private readonly MonthlyStatementBuilder $builder) {}

    public function execute(User $by, Store $store, StatementPeriod $period): FinalisedStatement
    {
        $store->loadMissing('vendor');

        if (! StatementAccess::mayFinalise($by, $store->vendor)) {
            throw new RuntimeException('Only the owner or GadgetPlug can finalise a statement.');
        }

        // A month still running would be frozen half-way and read as the month.
        if (! $period->isComplete()) {
            throw new RuntimeException('This period is not over yet. Finalise it once it has ended.');
        }

        return DB::transaction(function () use ($by, $store, $period) {
            $current = FinalisedStatement::query()
                ->where('store_id', $store->id)
                ->whereDate('period_from', $period->fromDate)
                ->whereDate('period_to', $period->toDate)
                ->lockForUpdate()
                ->orderByDesc('version')
                ->get();

            $payload = $this->builder->build($store, $period);
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
            $version = (int) ($current->max('version') ?? 0) + 1;

            $statement = FinalisedStatement::create([
                'vendor_id' => $store->vendor_id,
                'store_id' => $store->id,
                'period_type' => $period->type,
                'period_from' => $period->fromDate,
                'period_to' => $period->toDate,
                'period_label' => $period->label(),
                'version' => $version,
                'reference' => self::reference($store, $period, $version),
                'payload_json' => $json,
                'fingerprint' => hash('sha256', $json),
                'builder_version' => MonthlyStatementBuilder::VERSION,
                'is_provisional' => (bool) $payload['provisional']['is'],
                'finalised_by' => $by->id,
                'finalised_role' => StatementAccess::roleOf($by, $store->vendor),
                'finalised_at' => now(),
            ]);

            foreach ($current->whereNull('replaced_at') as $older) {
                $older->update(['replaced_at' => now(), 'replaced_by_id' => $statement->id]);
            }

            return $statement;
        });
    }

    /** MS-<branch>-<2026-11>-v1, or MS-<branch>-<from>-<to>-v1 for a custom range. */
    public static function reference(Store $store, StatementPeriod $period, int $version): string
    {
        $span = $period->type === 'month'
            ? substr($period->fromDate, 0, 7)
            : $period->fromDate.'-'.$period->toDate;

        return "MS-{$store->id}-{$span}-v{$version}";
    }
}
