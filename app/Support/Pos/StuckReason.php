<?php

declare(strict_types=1);

namespace App\Support\Pos;

/**
 * Why the server would not take a sale a till sent up, as a short code the
 * till and the owner's Refused offline sales page both act on.
 *
 * The till has its own copy of the wording (resources/js/pos/lib/stuckSales.js)
 * because it has to explain itself with no signal. Same codes, same order.
 */
final class StuckReason
{
    public const STOCK = 'insufficient_stock';

    public const PRICE = 'below_floor';

    public const BRANCH = 'branch';

    public const CASHIER = 'other_cashier';

    /** Not a refusal: something broke. The till tries these again by itself. */
    public const SERVER = 'server_problem';

    public const OTHER = 'refused';

    /** What each is called on the owner's page, and what puts it right. */
    public const LABELS = [
        self::STOCK => ['Not enough stock', "Correct this product's stock in the branch that sold it, then tap Retry all on the till."],
        self::PRICE => ['Price too low', 'On the till, tap Return to cart, correct the price and ring it again.'],
        self::BRANCH => ['Branch problem', 'Assign the cashier to the branch that made the sale. They sign out of the till, sign in again, then tap Retry all.'],
        self::CASHIER => ['Waiting for the cashier', 'The cashier who made the sale needs to sign in on that till.'],
        self::SERVER => ['Server problem', 'Tap Retry all on the till. If it comes back, contact support.'],
        self::OTHER => ['Refused', 'Read the reason, then use Retry or Return to cart on the till.'],
    ];

    public static function known(?string $code): string
    {
        return array_key_exists((string) $code, self::LABELS) ? (string) $code : self::OTHER;
    }
}
