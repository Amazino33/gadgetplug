<?php

declare(strict_types=1);

namespace App\Services\Reporting\Cards;

use App\Filament\Vendor\Pages\SalesByCategory;
use App\Models\Vendor;
use App\Services\Reporting\CategoryReport;
use App\Services\Reporting\SalesProfit\SalesProfitFilters;
use App\Support\Visibility;
use Carbon\CarbonImmutable;

// This month by category, from the same CategoryReport the page renders, so
// the card and the report cannot disagree. The leading category is the
// headline; a category that lost money this month is what needs attention,
// told only to those who may see profit.
class CategoryCardProvider implements ReportCardProvider
{
    public function summarize(int $vendorId, ?int $storeId = null): CardSummary
    {
        $vendor = Vendor::findOrFail($vendorId);
        $tz = config('reporting.timezone', 'Africa/Lagos');
        $now = CarbonImmutable::now($tz);

        $built = (new CategoryReport(new SalesProfitFilters(
            vendorId: $vendorId,
            from: $now->startOfMonth()->utc(),
            to: $now->endOfDay()->utc(),
            storeId: $storeId,
        )))->build();

        $selling = collect($built['rows'])->filter(fn (array $r) => $r['sales'] > 0);
        $top = $selling->first();

        $losing = Visibility::profit()
            ? $selling->filter(fn (array $r) => $r['costed_sales'] > 0 && $r['profit'] < 0)
            : collect();

        $headline = $top === null
            ? 'No sales yet this month'
            : 'Top this month: '.$top['name'].', '.number_format((float) $top['share'], 0).'% of sales';

        if ($losing->isNotEmpty()) {
            $headline .= ' · '.$losing->count().' '.($losing->count() === 1 ? 'category' : 'categories').' selling at a loss';
        }

        return new CardSummary(
            key: 'categories',
            title: 'By category',
            headline: $headline,
            actionableCount: $losing->isNotEmpty() ? $losing->count() : null,
            urgency: $losing->isNotEmpty() ? CardSummary::URGENCY_ATTENTION : CardSummary::URGENCY_CALM,
            link: SalesByCategory::getUrl(panel: 'vendor', tenant: $vendor),
            note: $selling->count() > 1 ? $selling->count().' categories sold something' : null,
        );
    }
}
