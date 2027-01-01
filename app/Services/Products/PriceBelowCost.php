<?php

declare(strict_types=1);

namespace App\Services\Products;

use App\Models\Procurement;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Pos\SaleLineCosting;
use App\Support\Visibility;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;

/**
 * Every way a product can be sold today at or below what it costs.
 *
 * cost_price is per base unit (one piece, one bottle), so a unit of N pieces
 * costs N × cost_price and its half costs half that. Each selling price the
 * product has — piece, half, crate, half crate, and the wholesale price of
 * each — is held up against the cost of what it sells.
 *
 * Used after a purchase changes the cost, by the Price check tab, and by the
 * till's below-cost warning, so all three agree on what "below cost" means.
 */
final class PriceBelowCost
{
    /** Prices within a kobo of cost count as at cost. */
    private const EPSILON = 0.005;

    /**
     * Whether a price for $pieces base units is at or below what they cost.
     * False when there is no price or no cost to hold it against.
     */
    public static function isAtOrBelow(mixed $price, ?float $costEach, int|float $pieces): bool
    {
        if ($costEach === null || $price === null || $price === '' || (float) $price <= 0) {
            return false;
        }

        return (float) $price <= $costEach * $pieces + self::EPSILON;
    }

    /**
     * The prices typed into a product form that sell at or below cost, as
     * sentences: "Pack ₦2,700.00 is at or below its cost ₦3,000.00 (12 × ₦250.00)".
     *
     * The piece's own retail price is not here: the forms already refuse a
     * selling price at or below the cost price. Everything else is — the
     * piece's wholesale and half, and every other unit's retail, wholesale
     * and half — because a pack priced under its pieces loses money on every
     * sale and nothing else stops it.
     *
     * @param  iterable<array{name?: mixed, conversion_factor?: mixed, price?: mixed, wholesale_price?: mixed, half_price?: mixed, is_active?: mixed}>  $units  the other units
     * @param  bool  $showCost  false for someone not allowed to see cost: names the price, not the cost
     * @return list<string>
     */
    public static function inForm(?float $costEach, string $baseName, mixed $wholesale, mixed $half, iterable $units, bool $showCost = true): array
    {
        if ($costEach === null || $costEach <= 0) {
            return [];
        }

        $money = fn (float $v) => '₦'.number_format($v, 2);
        $found = [];

        $test = function (string $label, mixed $price, float $pieces) use (&$found, $costEach, $money, $showCost) {
            if (! self::isAtOrBelow($price, $costEach, $pieces)) {
                return;
            }

            $cost = $costEach * $pieces;
            $found[] = $showCost
                ? sprintf('%s %s is at or below its cost %s%s', $label, $money((float) $price), $money($cost),
                    $pieces != 1 ? sprintf(' (%s × %s)', rtrim(rtrim(number_format($pieces, 1), '0'), '.'), $money($costEach)) : '')
                : sprintf('%s %s is at or below what it costs the shop', $label, $money((float) $price));
        };

        $baseName = trim($baseName) !== '' ? trim($baseName) : 'Piece';
        $test("{$baseName} wholesale", $wholesale, 1);
        $test("½ {$baseName}", $half, 0.5);

        foreach ($units as $unit) {
            if (array_key_exists('is_active', $unit) && ! $unit['is_active']) {
                continue;
            }

            $name = trim((string) ($unit['name'] ?? ''));
            $pieces = max(1, (int) ($unit['conversion_factor'] ?? 1));

            if ($name === '' || $pieces < 1) {
                continue;
            }

            $test($name, $unit['price'] ?? null, $pieces);
            $test("{$name} wholesale", $unit['wholesale_price'] ?? null, $pieces);
            $test("½ {$name}", $unit['half_price'] ?? null, $pieces / 2);
        }

        return $found;
    }

    /**
     * @return list<array{unit: string, pieces: int, price_type: string, price: float, cost: float, difference: float}>
     */
    public static function check(Product $product): array
    {
        $costEach = SaleLineCosting::knownCost($product->cost_price);

        if ($costEach === null) {
            return [];
        }

        $baseName = $product->base_unit ?: 'Piece';
        $found = [];

        $test = function (string $unit, int $pieces, string $type, mixed $price, float $cost) use (&$found) {
            if ($price === null || $price === '' || (float) $price <= 0) {
                return;
            }

            if ((float) $price <= $cost + self::EPSILON) {
                $found[] = [
                    'unit' => $unit,
                    'pieces' => $pieces,
                    'price_type' => $type,
                    'price' => round((float) $price, 2),
                    'cost' => round($cost, 2),
                    'difference' => round((float) $price - $cost, 2),
                ];
            }
        };

        $test($baseName, 1, 'retail', $product->price, $costEach);
        $test($baseName, 1, 'wholesale', $product->wholesale_price, $costEach);
        $test('½ '.$baseName, 1, 'half', $product->half_price, $costEach / 2);

        $units = $product->relationLoaded('units') ? $product->units : $product->units()->get();

        foreach ($units as $unit) {
            /** @var ProductUnit $unit */
            if ($unit->is_base || ! $unit->is_active) {
                continue;
            }

            $pieces = max(1, (int) $unit->conversion_factor);
            $cost = $costEach * $pieces;

            $test($unit->name, $pieces, 'retail', $unit->price, $cost);
            $test($unit->name, $pieces, 'wholesale', $unit->wholesale_price, $cost);
            $test('½ '.$unit->name, $pieces, 'half', $unit->half_price, $cost / 2);
        }

        return $found;
    }

    /**
     * A cost per piece that is higher than the piece's own selling price is
     * almost always the cost of a whole pack typed into the piece field. Says
     * which pack it looks like and what the cost per piece should be.
     *
     * @param  iterable<array{name?: mixed, price?: mixed, conversion_factor?: mixed}>  $units  the product's other units
     */
    public static function packCostWarning(mixed $cost, mixed $price, iterable $units, string $unitWord = 'piece'): ?string
    {
        $cost = is_numeric($cost) ? (float) $cost : 0.0;
        $price = is_numeric($price) ? (float) $price : 0.0;

        if ($cost <= 0 || $price <= 0 || $cost <= $price) {
            return null;
        }

        $pack = self::packFor($cost, $units);

        $word = mb_strtolower($unitWord);

        if ($pack === null) {
            return "This is more than the selling price per {$word}. If it is what you pay for a pack or crate, divide it by the number of {$word}s in it.";
        }

        return sprintf(
            'This looks like a %s cost. Cost per %s should be about ₦%s (₦%s ÷ %d).',
            mb_strtolower($pack['name']),
            $word,
            number_format($cost / $pack['factor'], 2),
            number_format($cost, 2),
            $pack['factor'],
        );
    }

    /**
     * The pack a cost per piece most likely belongs to: the cheapest pack that
     * still sells for at least that cost, otherwise the biggest. Null when the
     * product has no pack at all. The product form's warning and the
     * stock:fix-pack-costs repair both ask this, so they always agree.
     *
     * @param  iterable<array{name?: mixed, price?: mixed, conversion_factor?: mixed}>  $units  the product's other units
     * @return array{name: string, price: float, factor: int}|null
     */
    public static function packFor(float $cost, iterable $units): ?array
    {
        $packs = collect($units)
            ->map(fn ($u) => [
                'name' => trim((string) ($u['name'] ?? '')),
                'price' => is_numeric($u['price'] ?? null) ? (float) $u['price'] : 0.0,
                'factor' => max(1, (int) ($u['conversion_factor'] ?? 1)),
            ])
            ->filter(fn (array $u) => $u['name'] !== '' && $u['factor'] > 1);

        return $packs->filter(fn (array $u) => $u['price'] >= $cost)->sortBy('price')->first()
            ?? $packs->sortByDesc('factor')->first();
    }

    /**
     * After a purchase is received: if it left any product selling at or below
     * cost in any unit, tell the people who look after prices.
     *
     * @return Collection<int, array{product: Product, problems: list<array>}>
     */
    public static function notifyForPurchase(Procurement $procurement): Collection
    {
        $products = Product::query()
            ->whereIn('id', $procurement->items()->pluck('product_id')->unique())
            ->with('units')
            ->get();

        $flagged = $products
            ->map(fn (Product $product) => ['product' => $product, 'problems' => self::check($product)])
            ->filter(fn (array $row) => $row['problems'] !== [])
            ->values();

        if ($flagged->isEmpty()) {
            return $flagged;
        }

        $vendor = Vendor::find($procurement->vendor_id);

        if (! $vendor) {
            return $flagged;
        }

        $lines = $flagged->take(5)->map(function (array $row) {
            $first = $row['problems'][0];
            $label = $first['price_type'] === 'wholesale' ? $first['unit'].' (wholesale)' : $first['unit'];

            return sprintf(
                '%s — %s sells at ₦%s, costs ₦%s',
                $row['product']->name,
                $label,
                number_format($first['price'], 2),
                number_format($first['cost'], 2),
            );
        });

        $more = $flagged->count() > 5 ? "\n…and ".($flagged->count() - 5).' more.' : '';

        foreach (self::recipients($vendor) as $user) {
            Notification::make()
                ->title($flagged->count() === 1
                    ? 'A product now sells at or below cost'
                    : $flagged->count().' products now sell at or below cost')
                ->body("Purchase {$procurement->reference} changed the cost. Update the selling price before the next sale:\n".$lines->implode("\n").$more)
                ->icon('heroicon-o-exclamation-triangle')
                ->danger()
                ->sendToDatabase($user);
        }

        return $flagged;
    }

    /**
     * The shop's owner and everyone allowed to see cost prices — the people
     * who can act on a price that is under cost.
     *
     * @return Collection<int, User>
     */
    public static function recipients(Vendor $vendor): Collection
    {
        return $vendor->users()->get()
            ->filter(fn (User $user) => Visibility::cost($user, $vendor))
            ->push($vendor->user)
            ->filter()
            ->unique('id')
            ->values();
    }
}
