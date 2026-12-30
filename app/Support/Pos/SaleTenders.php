<?php

declare(strict_types=1);

namespace App\Support\Pos;

use Illuminate\Validation\ValidationException;

/**
 * Whether what a split sale was paid with comes to what the sale cost.
 *
 * Shared by the counter and the offline sync path, so a sale is judged the
 * same whichever way it arrives. Compared in kobo: the till's sums are floats.
 */
final class SaleTenders
{
    /**
     * @param  iterable<array{method?: string, amount?: mixed}>  $payments
     *
     * @throws ValidationException
     */
    public static function check(iterable $payments, float $total): void
    {
        $kobo = fn ($amount): int => (int) round((float) $amount * 100);

        $payments = collect($payments);
        $over = $payments->sum(fn ($p) => $kobo($p['amount'] ?? 0)) - $kobo($total);

        // One kobo either way is rounding.
        if (abs($over) <= 1) {
            return;
        }

        // A till built before splits had to be exact could take more cash than
        // was due and hand back change. Those sales may still be waiting to
        // upload, and change can only ever come out of the cash part.
        $cash = $payments->where('method', 'cash')->sum(fn ($p) => $kobo($p['amount'] ?? 0));

        if ($over > 0 && $over <= $cash) {
            return;
        }

        throw ValidationException::withMessages([
            'payments' => 'The payments on this sale do not add up to its total.',
        ]);
    }

    /** @param  iterable<array{method?: string}>|null  $payments */
    public static function hasDebt(?string $paymentMethod, ?iterable $payments): bool
    {
        return $paymentMethod === 'debt'
            || ($paymentMethod === 'split' && collect($payments ?? [])->contains(fn ($p) => ($p['method'] ?? null) === 'debt'));
    }
}
