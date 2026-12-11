<?php

declare(strict_types=1);

namespace App\Support\Pos;

/**
 * One tender on one sale: how much of it was paid how.
 *
 * $amount is what the business kept on this tender — for cash, what was handed
 * over less the change given back out of the same drawer. That is the figure a
 * cash count or a Moniepoint statement is checked against, so it is the one
 * every total adds up. $received and $change are kept beside it so a row reads
 * the way the counter saw it: ₦10,000 handed over, ₦1,500 back, ₦8,500 kept.
 *
 * $fromSale marks a line built from the sale's own columns because the sale has
 * no pos_sale_payments rows — every single-tender sale on main. A sale is read
 * one way or the other, never both, which is what keeps a later backfill of
 * those rows from counting the same money twice.
 */
final readonly class PaymentLine
{
    public function __construct(
        public string $method,
        public float $amount,
        public float $received,
        public float $change,
        public ?string $reference,
        public bool $fromSale,
        public ?string $senderName = null,
    ) {}
}
