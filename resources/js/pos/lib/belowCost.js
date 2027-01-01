/**
 * Whether a cart line sells at or below what the goods cost the shop.
 *
 * The till never learns the cost: the server sends, for each unit and price,
 * only a yes/no (below_cost, wholesale_below_cost, half_below_cost), worked out
 * by PriceBelowCost::isAtOrBelow — the same rule as the Price check tab.
 *
 * A line whose price the cashier raised above the list price is not flagged:
 * the flag describes the list price, and the device cannot tell whether the
 * new price clears the cost.
 */

import { hasHalf } from './halves';

export function isBelowCost(item) {
    if (!item) return false;

    const price = Number(item.price);
    const list  = Number(item.listPrice ?? item.price);

    if (Number.isFinite(price) && Number.isFinite(list) && price > list + 0.005) return false;

    const qty = Number(item.qty ?? 0);

    // A wholesale half is exactly half the wholesale price, so it is below
    // cost exactly when the whole unit is.
    if (item.price_type === 'wholesale') return Boolean(item.wholesale_below_cost);

    // ½ alone sells at the half price only; 1½ sells a whole unit and a half.
    if (qty > 0 && hasHalf(qty)) {
        return Boolean(item.half_below_cost) || (qty >= 1 && Boolean(item.below_cost));
    }

    return Boolean(item.below_cost);
}

/** The lines of a cart that sell at or below cost. */
export function belowCostLines(cart = []) {
    return (cart ?? []).filter(isBelowCost);
}
