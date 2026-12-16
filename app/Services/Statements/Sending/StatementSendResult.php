<?php

declare(strict_types=1);

namespace App\Services\Statements\Sending;

final readonly class StatementSendResult
{
    /** @param  string  $status  sent | failed | link_generated | queued */
    public function __construct(
        public string $status,
        public ?int $deliveryMessageId = null,
        public ?string $error = null,
    ) {}

    public function failed(): bool
    {
        return $this->status === 'failed';
    }
}
