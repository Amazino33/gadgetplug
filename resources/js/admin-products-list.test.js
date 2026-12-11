import { describe, expect, it } from 'vitest';
import { TILES, baseFilter, hydrate, sortRows } from './admin-products-list.js';

const COLUMNS = ['id', 'name', 'online_name', 'vendor', 'category', 'brand', 'sku', 'barcode', 'status', 'price', 'photo', 'photos', 'online', 'show_online', 'source', 'supplier', 'resellers', 'created', 'commission', 'discount'];
const VENDORS = { 1: 'Beta Stores', 2: 'Alpha', 3: 'Gamma' };

const row = (o) => {
    const base = { id: 1, name: 'Item', online_name: null, vendor: 1, category: null, brand: null, sku: null, barcode: null, status: 'published', price: 100, photo: null, photos: 0, online: false, show_online: true, source: null, supplier: null, resellers: 0, created: 0, commission: null, discount: null, ...o };
    return hydrate(COLUMNS, [COLUMNS.map((c) => base[c])], VENDORS)[0];
};

const rows = [
    row({ id: 1, name: 'Sugar 1kg', vendor: 2, photos: 0, barcode: '6151100001' }),
    row({ id: 2, name: 'Milk', vendor: 1, photos: 1, photo: 'm.jpg', online: true, online_name: 'Peak Milk 400g' }),
    row({ id: 3, name: 'Rice', vendor: 1, photos: 3, photo: 'r.jpg', category: 5, status: 'draft' }),
    row({ id: 4, name: 'Listing', vendor: 3, source: 2, supplier: 'Shop A', photos: 1 }),
    row({ id: 5, name: 'Phone', vendor: 2, resellers: 2, photos: 2, show_online: false }),
];
const ids = (list) => list.map((r) => r.id);
const tile = (key) => ids(rows.filter(TILES[key].test));

describe('tiles', () => {
    it('sort products by their photos', () => {
        expect(tile('no_photo')).toEqual([1]);
        expect(tile('one_photo')).toEqual([2, 4]);
        expect(tile('has_photo')).toEqual([2, 3, 4, 5]);
    });

    it('count online names only where a product has its own to fill in', () => {
        expect(tile('no_online_name')).toEqual([1, 3, 5]);
        expect(tile('online')).toEqual([2]);
        expect(tile('hidden')).toEqual([5]);
    });

    it('tell own stock, supplier products and resold listings apart', () => {
        expect(tile('own')).toEqual([1, 2, 3]);
        expect(tile('supplier')).toEqual([5]);
        expect(tile('linked')).toEqual([4]);
    });
});

describe('filters', () => {
    it('by vendor, category, status and "no category"', () => {
        expect(ids(baseFilter(rows, { vendor: '1' }))).toEqual([2, 3]);
        expect(ids(baseFilter(rows, { category: '5' }))).toEqual([3]);
        expect(ids(baseFilter(rows, { category: 'none' }))).toEqual([1, 2, 4, 5]);
        expect(ids(baseFilter(rows, { status: 'draft' }))).toEqual([3]);
    });

    it('search every word, the online name too, and #id for one product', () => {
        expect(ids(baseFilter(rows, { search: 'peak 400' }))).toEqual([2]);
        expect(ids(baseFilter(rows, { search: '6151100001' }))).toEqual([1]);
        expect(ids(baseFilter(rows, { search: 'beta rice' }))).toEqual([3]);
        expect(ids(baseFilter(rows, { search: '#4' }))).toEqual([4]);
        expect(ids(baseFilter(rows, { focus: '5' }))).toEqual([5]);
    });
});

describe('sorting', () => {
    it('groups by vendor name, then product name', () => {
        expect(ids(sortRows(rows, 'vendor', VENDORS))).toEqual([5, 1, 2, 3, 4]);
    });

    it('puts the products needing photos first', () => {
        expect(ids(sortRows(rows, 'photos', {}))[0]).toBe(1);
    });
});
