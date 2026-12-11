<?php

declare(strict_types=1);

namespace App\Services\Reporting\SalesProfit;

use Carbon\CarbonImmutable;

/**
 * What the Sales & Profit report is looking at. Built by the page from the
 * filter form and the user's own branch access; every query reads it.
 */
final class SalesProfitFilters
{
    public const CHANNELS = ['pos' => 'Shop (POS)', 'online' => 'Online'];

    /**
     * @param  list<int>|null  $storeIds  branches this user may see; null = all
     */
    public function __construct(
        public readonly int $vendorId,
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly ?array $storeIds = null,
        // Online orders belong to no branch, so only someone who sees every
        // branch sees them.
        public readonly bool $includeOnline = true,
        public readonly ?string $timeFrom = null,
        public readonly ?string $timeTo = null,
        public readonly ?int $storeId = null,
        public readonly ?int $cashierId = null,
        public readonly ?int $categoryId = null,
        public readonly ?string $unit = null,
        public readonly ?string $paymentMethod = null,
        public readonly ?string $channel = null,
        public readonly string $search = '',
        public readonly float $lowMargin = 5.0,
    ) {}

    /**
     * True when a filter narrows the lines below whole receipts, so refunds
     * (which are kept per receipt) cannot honestly be matched against them.
     */
    public function narrowsLines(): bool
    {
        return $this->timeFrom !== null || $this->timeTo !== null
            || $this->cashierId !== null || $this->categoryId !== null
            || $this->unit !== null || $this->paymentMethod !== null
            || $this->channel === 'online' || trim($this->search) !== '';
    }

    public function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }
}
