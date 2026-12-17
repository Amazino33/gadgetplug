import { describe, expect, it } from 'vitest';
import { missingFor } from './missing';

describe('missingFor', () => {
    it('a count task expects what is mapped to its aisles, less what is done elsewhere', () => {
        const pack = { task: { type: 'count', aisles: [{ id: 1, expected: [10, 11, 12] }] }, done: { 12: ['Mon 7 Dec', ['Aisle 2']] } };

        expect(missingFor(pack, [{ productId: 10 }])).toEqual([11]);
    });

    it('a list count (from a schedule) expects its list, less what is done elsewhere and what is counted here', () => {
        const pack = {
            task: { type: 'count', quick: true, list: [20, 21, 22, 23], aisles: [{ id: 5, quick: true, expected: [] }] },
            done: { 23: ['Mon 7 Dec', ['Aisle 1']] },
        };

        expect(missingFor(pack, [{ productId: 20 }, { productId: 21, syncStatus: 'rejected' }])).toEqual([21, 22]);
    });

    it('a recount expects its products', () => {
        const pack = { task: { type: 'recount', recount: [30, 31], aisles: [] }, done: {} };

        expect(missingFor(pack, [{ productId: 31 }])).toEqual([30]);
    });
});
