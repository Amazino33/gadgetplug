<?php

declare(strict_types=1);

namespace App\Services\Pos;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

// A manager's yes to one discount on one checkout, carried by the till to the
// sale it belongs to.
//
// The till used to send the approver's user id with the sale, and the server
// stored whatever id it was given — so the record of who allowed a discount was
// only ever the till's say-so, and a discount with no approval at all went
// through as long as it stayed above the price floor. The PIN is now checked
// once, here, and what the till carries away is a signed statement of exactly
// what was approved: which vendor, which checkout, who, how much, and until
// when. The sale is refused if the statement does not match it.
//
// Signed with the app key rather than stored: an approval has to survive the
// till going offline between the PIN and the sale, and a signature is checked
// the same whether the sale arrives a second later or the next morning.
final class DiscountApproval
{
    // Time from the PIN to ringing the sale, not to syncing it. Long enough for
    // a customer to finish shopping after a discount is agreed; short enough
    // that a token cannot be kept and reused on a later checkout's clock.
    public const TTL_MINUTES = 30;

    // Absorbs the gap between the till's server-corrected clock and this one.
    private const LEEWAY_SECONDS = 120;

    // Money compared in naira; this only absorbs float noise.
    private const EPSILON = 0.01;

    /**
     * @param  'fixed'|'percentage'  $type
     * @param  float  $value  Naira for a fixed discount, percent for a percentage.
     * @return array{token: string, expires_at: string}
     */
    public function issue(int $vendorId, string $checkoutId, int $approverId, string $type, float $value): array
    {
        $issuedAt = CarbonImmutable::now();
        $expiresAt = $issuedAt->addMinutes(self::TTL_MINUTES);

        $body = self::encode(json_encode([
            'v' => $vendorId,
            'c' => $checkoutId,
            'a' => $approverId,
            't' => $type,
            'x' => round($value, 2),
            'i' => $issuedAt->getTimestamp(),
            'e' => $expiresAt->getTimestamp(),
        ]));

        return [
            'token' => $body.'.'.self::sign($body),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /**
     * Who approved this sale's cart discount, or null when nobody needed to.
     *
     * $tokenSent says whether the payload carried the approval field at all,
     * even as null. A till built before tokens existed never sends it; during
     * the grace window (config pos.legacy_discount_until) its discounted sales
     * are still accepted, with no approver recorded, so a till that has not
     * reloaded since the deploy does not strand sales whose goods have already
     * left. A till that does send the field is always held to it.
     *
     * @param  float  $discount  The cart discount in naira, as the sale carries it.
     * @param  float  $subtotal  The goods before the cart discount, from the server's own lines.
     *
     * @throws ValidationException
     */
    public function approverFor(
        int $vendorId,
        ?string $checkoutId,
        bool $tokenSent,
        ?string $token,
        float $discount,
        float $subtotal,
        CarbonInterface $soldAt,
    ): ?int {
        if ($discount < self::EPSILON) {
            return null;
        }

        if (! $tokenSent && self::legacyGraceOpen()) {
            return null;
        }

        $claims = $token !== null && $checkoutId !== null ? $this->claims($token) : null;

        if ($claims === null) {
            self::refuse("A manager's approval is needed for the discount on this sale.");
        }

        if ($claims['v'] !== $vendorId || $claims['c'] !== $checkoutId) {
            self::refuse('The discount approval on this sale was given for a different sale.');
        }

        // Only the far end is checked. A refused sale pulled back into the cart
        // keeps the time its goods actually left, so a discount approved on it
        // afterwards legitimately predates nothing — the checkout id is what
        // stops an approval being carried to another sale.
        if ($soldAt->getTimestamp() > $claims['e'] + self::LEEWAY_SECONDS) {
            self::refuse('The discount approval on this sale had expired when the sale was made.');
        }

        $allowed = $claims['t'] === 'percentage'
            ? round($subtotal * min($claims['x'], 100) / 100, 2)
            : $claims['x'];

        // A percentage is the most that may come off: the cart can only have
        // shrunk since, and the same percentage of less is less. A fixed amount
        // is exactly what the manager agreed to.
        $matches = $claims['t'] === 'percentage'
            ? $discount <= $allowed + self::EPSILON
            : abs($discount - $allowed) <= self::EPSILON;

        if (! $matches) {
            self::refuse('The discount on this sale is not the one the manager approved.');
        }

        return $claims['a'];
    }

    /** Whether tills without approval tokens are still being accepted. */
    public static function legacyGraceOpen(): bool
    {
        $until = config('pos.legacy_discount_until');

        return filled($until) && CarbonImmutable::now()->lessThanOrEqualTo(CarbonImmutable::parse($until)->endOfDay());
    }

    /**
     * The signed claims, or null if the token is malformed or was not signed here.
     *
     * @return array{v: int, c: string, a: int, t: string, x: float, i: int, e: int}|null
     */
    private function claims(string $token): ?array
    {
        $parts = explode('.', $token);

        if (count($parts) !== 2 || ! hash_equals(self::sign($parts[0]), $parts[1])) {
            return null;
        }

        $claims = json_decode((string) self::decode($parts[0]), true);

        if (! is_array($claims)
            || ! is_int($claims['v'] ?? null) || ! is_string($claims['c'] ?? null) || ! is_int($claims['a'] ?? null)
            || ! in_array($claims['t'] ?? null, ['fixed', 'percentage'], true)
            || ! is_numeric($claims['x'] ?? null) || ! is_int($claims['i'] ?? null) || ! is_int($claims['e'] ?? null)) {
            return null;
        }

        $claims['x'] = (float) $claims['x'];

        return $claims;
    }

    private static function sign(string $body): string
    {
        return self::encode(hash_hmac('sha256', 'pos-discount|'.$body, (string) config('app.key'), true));
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): string|false
    {
        return base64_decode(strtr($text, '-_', '+/'), true);
    }

    private static function refuse(string $message): never
    {
        throw ValidationException::withMessages(['discount_approval' => $message]);
    }
}
