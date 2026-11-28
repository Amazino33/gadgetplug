import { describe, expect, it } from 'vitest';
import { TABS, visibleRows } from './tabs';
import { gap, naira, nairaShort } from './format';

const rows = [
    { id: 1, product: 'Peak Milk 400g', counter: 'Ada', aisles: ['A07 · Aisle 7'], status: 'pending', needsRecount: true, gap: -50 },
    { id: 2, product: 'Milo Refill', counter: 'Chika', aisles: ['A01'], status: 'pending', needsRecount: false, gap: 60 },
    { id: 3, product: 'Dettol Soap', counter: 'Ada', aisles: [], status: 'approved', needsRecount: false, gap: -2 },
    { id: 4, product: 'Coke 50cl', counter: 'Emeka', aisles: [], status: 'sent_to_recount', needsRecount: false, gap: -1 },
];

const ids = (list) => list.map((r) => r.id);

describe('the lists', () => {
    it('To decide holds what is waiting; the narrower lists are inside it', () => {
        expect(ids(visibleRows(rows, 'decide', ''))).toEqual([1, 2]);
        expect(ids(visibleRows(rows, 'recount', ''))).toEqual([1]);
        expect(ids(visibleRows(rows, 'short', ''))).toEqual([1]);
        expect(ids(visibleRows(rows, 'recounting', ''))).toEqual([4]);
        expect(ids(visibleRows(rows, 'approved', ''))).toEqual([3]);
        expect(ids(visibleRows(rows, 'all', ''))).toEqual([1, 2, 3, 4]);
    });

    it('finds by product, counter or aisle, every word in any order', () => {
        expect(ids(visibleRows(rows, 'all', 'ada'))).toEqual([1, 3]);
        expect(ids(visibleRows(rows, 'all', 'milk peak'))).toEqual([1]);
        expect(ids(visibleRows(rows, 'all', 'aisle 7'))).toEqual([1]);
        expect(ids(visibleRows(rows, 'decide', 'soap'))).toEqual([]);
    });

    it('an unknown list falls back to To decide', () => {
        expect(ids(visibleRows(rows, 'nonsense', ''))).toEqual([1, 2]);
        expect(TABS[0].key).toBe('decide');
    });
});

describe('figures', () => {
    it('gaps carry their sign, and a match is a tick', () => {
        expect(gap(-50)).toBe('−50');
        expect(gap(60)).toBe('+60');
        expect(gap(0)).toBe('✓');
        expect(gap(2.5)).toBe('+2.5');
    });

    it('naira, signed when asked, short for chips', () => {
        expect(naira(-2000, { sign: true })).toBe('−₦2,000');
        expect(naira(98000, { sign: true })).toBe('+₦98,000');
        expect(naira(null)).toBeNull();
        expect(nairaShort(133000)).toBe('₦133k');
        expect(nairaShort(1250000)).toBe('₦1.3m');
    });
});
