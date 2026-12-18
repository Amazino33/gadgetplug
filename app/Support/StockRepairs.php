<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder;

/**
 * Stock movements that fix the records rather than record a count.
 *
 * Data-repair commands write 'stock_repair' (from 2026-12-18). Before that
 * they wrote 'audit_correction', the old Inventory Count's own type, and the
 * ledger is never edited, so those older rows are told apart by the
 * reference their commands always gave them. Neither kind is ever "found by a
 * count": the statement shows them on a line of their own.
 */
final class StockRepairs
{
    public const TYPE = 'stock_repair';

    /** References the repair commands wrote on 'audit_correction' rows. */
    public const OLD_REFERENCE_PREFIXES = [
        'Reversal — Audit #',
        'Corrected — Audit #',
        'Restore from overwrite — count #',
    ];

    /** Limit a ledger query to repair rows, new type and old. */
    public static function only(Builder|QueryBuilder $query): Builder|QueryBuilder
    {
        return $query->where(fn ($q) => $q
            ->where('transaction_type', self::TYPE)
            ->orWhere(fn ($old) => $old
                ->where('transaction_type', 'audit_correction')
                ->where(fn ($ref) => self::referenceIsRepair($ref))));
    }

    /** Leave repair rows out of a ledger query (any type kept otherwise). */
    public static function except(Builder|QueryBuilder $query): Builder|QueryBuilder
    {
        return $query->where('transaction_type', '!=', self::TYPE)
            ->where(fn ($q) => $q
                ->where('transaction_type', '!=', 'audit_correction')
                ->orWhereNull('reference')
                ->orWhere(fn ($ref) => self::referenceIsNotRepair($ref)));
    }

    /**
     * SQL that is 1 for a repair row (new type, or an old one by its
     * reference) and 0 otherwise, for grouped queries. The prefixes are fixed
     * text with no quotes, so they are written in as they are.
     */
    public static function sqlFlag(): string
    {
        $old = implode(' OR ', array_map(
            fn (string $prefix) => "reference LIKE '".$prefix."%'",
            self::OLD_REFERENCE_PREFIXES,
        ));

        return "CASE WHEN transaction_type = '".self::TYPE."' OR (transaction_type = 'audit_correction' AND ({$old})) THEN 1 ELSE 0 END";
    }

    public static function isRepair(?string $type, ?string $reference): bool
    {
        if ($type === self::TYPE) {
            return true;
        }

        if ($type !== 'audit_correction' || $reference === null) {
            return false;
        }

        foreach (self::OLD_REFERENCE_PREFIXES as $prefix) {
            if (str_starts_with($reference, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function referenceIsRepair($query): void
    {
        foreach (self::OLD_REFERENCE_PREFIXES as $i => $prefix) {
            $i === 0
                ? $query->where('reference', 'like', self::like($prefix))
                : $query->orWhere('reference', 'like', self::like($prefix));
        }
    }

    private static function referenceIsNotRepair($query): void
    {
        foreach (self::OLD_REFERENCE_PREFIXES as $prefix) {
            $query->where('reference', 'not like', self::like($prefix));
        }
    }

    /** The prefixes are fixed text with no LIKE wildcards in them. */
    private static function like(string $prefix): string
    {
        return $prefix.'%';
    }
}
