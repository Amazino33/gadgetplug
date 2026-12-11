<?php

declare(strict_types=1);

namespace App\Services\Export\PosSales;

use App\Support\Pos\BusinessDate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * What one shop sales export covers.
 *
 * Plain values only, so the same object travels into a queued job as an array
 * and comes back out unchanged. Dates are Lagos trading days (Y-m-d); bounds()
 * turns them into the stored-UTC window every query compares against.
 *
 * The payment method and status filters narrow the sales themselves. Refunds,
 * cash out and debt repayments are not sales and have no tender or status of
 * the same kind, so they follow the date, branch and cashier only — and the
 * expected-cash figure, which needs all of them together, is only worked out
 * when neither sale filter is in force.
 */
final readonly class PosSalesExportFilters
{
    public const METHODS = ['cash', 'card', 'bank_transfer', 'split', 'debt'];

    public const STATUSES = ['completed', 'voided', 'refunded', 'partial_refund'];

    public const FORMAT_XLSX = 'xlsx';

    public const FORMAT_CSV = 'csv';

    public function __construct(
        public string $from,
        public string $to,
        public ?int $storeId = null,
        public ?int $cashierId = null,
        public ?string $method = null,
        public ?string $status = null,
        public string $format = self::FORMAT_XLSX,
        public bool $includeCosts = true,
        /** The branches this person may see; null for every branch (the owner). */
        public ?array $allowedStoreIds = null,
    ) {}

    public static function fromArray(array $data): self
    {
        $from = filled($data['from'] ?? null) ? CarbonImmutable::parse($data['from'])->toDateString() : BusinessDate::today();
        $to   = filled($data['to'] ?? null) ? CarbonImmutable::parse($data['to'])->toDateString() : $from;

        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }

        return new self(
            from: $from,
            to: $to,
            storeId: filled($data['store_id'] ?? null) ? (int) $data['store_id'] : null,
            cashierId: filled($data['cashier_id'] ?? null) ? (int) $data['cashier_id'] : null,
            method: in_array($data['method'] ?? null, self::METHODS, true) ? $data['method'] : null,
            status: in_array($data['status'] ?? null, self::STATUSES, true) ? $data['status'] : null,
            format: ($data['format'] ?? null) === self::FORMAT_CSV ? self::FORMAT_CSV : self::FORMAT_XLSX,
            includeCosts: (bool) ($data['include_costs'] ?? true),
            allowedStoreIds: isset($data['allowed_store_ids'])
                ? array_values(array_map('intval', (array) $data['allowed_store_ids']))
                : null,
        );
    }

    public function toArray(): array
    {
        return [
            'from'              => $this->from,
            'to'                => $this->to,
            'store_id'          => $this->storeId,
            'cashier_id'        => $this->cashierId,
            'method'            => $this->method,
            'status'            => $this->status,
            'format'            => $this->format,
            'include_costs'     => $this->includeCosts,
            'allowed_store_ids' => $this->allowedStoreIds,
        ];
    }

    /** @return array{0: CarbonInterface, 1: CarbonInterface} */
    public function bounds(): array
    {
        return [BusinessDate::boundsFor($this->from)[0], BusinessDate::boundsFor($this->to)[1]];
    }

    /**
     * Whether rows must be limited to some branches: one was picked, or this
     * person may only see some of them.
     */
    public function restrictsStores(): bool
    {
        return $this->storeId !== null || $this->allowedStoreIds !== null;
    }

    /** Calendar days covered, both ends included. */
    public function days(): int
    {
        return (int) CarbonImmutable::parse($this->from)->diffInDays(CarbonImmutable::parse($this->to)) + 1;
    }

    /** Whether the sales are narrowed by something other than when, where and who. */
    public function narrowsSales(): bool
    {
        return $this->method !== null || $this->status !== null;
    }

    public function extension(): string
    {
        return $this->format === self::FORMAT_CSV ? 'zip' : 'xlsx';
    }
}
