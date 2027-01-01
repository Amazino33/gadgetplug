import { describe, expect, it } from 'vitest';
import { belowCostLines, isBelowCost } from './belowCost';
import { lineFields } from './units';

// The till warns when a line sells at or below cost, from yes/no flags the
// server sends; it never learns the cost itself.

const roll = { id: 2, name: 'roll', conversion_factor: 10, price: 400, min_price: 400, below_cost: true, half_below_cost: true };
const pack = { id: 1, name: 'pack', conversion_factor: 1, price: 400, min_price: 400, is_base: true, below_cost: false, half_below_cost: false };

const line = (unit, over = {}) => ({ id: 9, name: 'Cadbury Hot Choco', qty: 1, ...lineFields(unit), ...over });

describe('isBelowCost', () => {
    it('flags a line sold in a unit priced at or below its cost', () => {
        expect(isBelowCost(line(roll))).toBe(true);
        expect(isBelowCost(line(pack))).toBe(false);
    });

    it('uses the wholesale flag on a wholesale line', () => {
        const unit = { ...pack, wholesale_price: 300, wholesale_below_cost: true };

        expect(isBelowCost(line(unit, lineFields(unit, 'wholesale')))).toBe(true);
        expect(isBelowCost(line(unit))).toBe(false);
    });

    it('uses the half flag for a lone half, and both for one and a half', () => {
        const crate = { ...roll, below_cost: false, half_below_cost: true };

        expect(isBelowCost(line(crate, { qty: 0.5 }))).toBe(true);
        expect(isBelowCost(line({ ...crate, half_below_cost: false }, { qty: 0.5 }))).toBe(false);
        expect(isBelowCost(line({ ...roll, half_below_cost: false }, { qty: 1.5 }))).toBe(true);
    });

    it('stops flagging a line the cashier priced above its list price', () => {
        expect(isBelowCost(line(roll, { price: 3500 }))).toBe(false);
    });

    it('reads nothing into a line from an older catalogue without flags', () => {
        expect(isBelowCost({ id: 1, name: 'Old', price: 100, listPrice: 100, qty: 1 })).toBe(false);
    });
});

describe('belowCostLines', () => {
    it('lists only the lines below cost', () => {
        const cart = [line(pack), line(roll)];

        expect(belowCostLines(cart).map((l) => l.unit_name)).toEqual(['roll']);
        expect(belowCostLines(undefined)).toEqual([]);
    });
});
