<?php

declare(strict_types=1);

namespace App\Services\Reporting;

use Carbon\CarbonImmutable;

/**
 * Short notes that sit beside a profit figure, worded the same on every
 * screen.
 */
final class ProfitNotes
{
    public const CORRECTED_FOR_REFUNDS = 'Profit figures corrected for refunds.';

    /**
     * Shown for about a week after refunds started taking back the cost of
     * returned goods, because past days' profit changed when that happened.
     */
    public static function correction(): ?string
    {
        $until = config('reporting.profit_correction_note_until');

        if (blank($until)) {
            return null;
        }

        $tz = config('reporting.timezone', 'Africa/Lagos');

        return CarbonImmutable::now($tz)->startOfDay()->lte(CarbonImmutable::parse($until, $tz)->startOfDay())
            ? self::CORRECTED_FOR_REFUNDS
            : null;
    }

    /** "₦12,500 of sales have no cost price and are left out of profit." */
    public static function noCost(float $noCostRevenue): ?string
    {
        if ($noCostRevenue < 0.005) {
            return null;
        }

        return '₦'.number_format($noCostRevenue, 2).' of sales have no cost price and are left out of profit and margin.';
    }
}
