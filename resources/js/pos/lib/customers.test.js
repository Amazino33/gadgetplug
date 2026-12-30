import 'fake-indexeddb/auto';
import Dexie from 'dexie';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import api from './api';
import { db } from './db';
import {
    addCustomer, clearDeviceData, customersAsOf, customersOf, noteCustomerSale, pushNewCustomers,
    recentCustomers, refreshCustomers, searchCustomers, topSpenders, updateCustomer,
} from './customers';
import { localSales, recordSale, takeBackRefusedSale } from './salesHistory';
import { computeExpectation, dayRows } from './cashUp';

vi.mock('./api', () => ({ default: { get: vi.fn(), post: vi.fn(), patch: vi.fn() } }));

const ada = { id: 1, vendor_id: 2, client_ref: null, name: 'Ada Obi', phone: '08031234567', email: 'ada@example.com', visits: 3, total_spent: 9000, amount_owed: 500, credit_limit: null };
const bola = { id: 2, vendor_id: 2, client_ref: null, name: 'Bola Ade', phone: '08050000001', email: null, visits: 9, total_spent: 90000, amount_owed: 0, credit_limit: null };

const setOnline = (value) => Object.defineProperty(navigator, 'onLine', { configurable: true, value });
const refused = (status, data) => Object.assign(new Error('refused'), { response: { status, data } });

/** A server holding these customers, answering as PosCustomerController does. */
let server;
const serve = (rows, changes = null) => {
    server = rows;
    api.get.mockImplementation(async (url, { params }) => {
        if (url === '/customers/all') {
            const page = server.filter((r) => r.id > params.after_id).slice(0, 2);
            return { data: { customers: page, next: page.length === 2 ? page[1].id : null } };
        }
        if (url === '/customers/changes') {
            return { data: { cursor: 1000, total: server.length, ...(params.since ? { changed: [], removed: [], ...changes } : {}) } };
        }
        throw new Error(url);
    });
};
const calls = (url) => api.get.mock.calls.filter(([u]) => u === url).length;

beforeEach(async () => {
    localStorage.clear();
    localStorage.setItem('pos_token', 't');
    localStorage.setItem('pos_vendor_id', '2');
    vi.clearAllMocks();
    setOnline(true);
    await Promise.all([db.tillCustomers.clear(), db.sales.clear(), db.offlineSales.clear()]);
});
afterEach(() => setOnline(true));

describe('keeping every customer on the till', () => {
    it('downloads them all, page by page, then asks only for changes', async () => {
        const many = [1, 2, 3, 4, 5].map((id) => ({ ...ada, id, name: `C${id}`, phone: `0803000000${id}` }));
        serve(many);

        await refreshCustomers(2);
        expect(await customersOf(2)).toHaveLength(5);
        expect(calls('/customers/all')).toBe(3);
        expect(customersAsOf(2)).toBe(new Date(1000_000).toISOString());

        serve([...many.slice(1), { ...bola, id: 9 }], { changed: [{ ...bola, id: 9 }], removed: [1] });
        await refreshCustomers(2);

        expect((await customersOf(2)).map((r) => r.id).sort()).toEqual([2, 3, 4, 5, 9]);
        expect(calls('/customers/all')).toBe(3);
    });

    it('downloads again when it holds a different number of people than the server', async () => {
        serve([ada, bola]);
        await refreshCustomers(2);
        serve([ada]);
        await refreshCustomers(2);

        expect((await customersOf(2)).map((r) => r.id)).toEqual([1]);
    });

    it('keeps what it has when the server cannot be reached, and never saves another shop\'s', async () => {
        serve([ada, { ...bola, vendor_id: 7 }]);
        await refreshCustomers(2);
        expect((await db.tillCustomers.toArray()).map((r) => r.id)).toEqual([1]);

        api.get.mockRejectedValue(new Error('Network Error'));
        await expect(refreshCustomers(2)).resolves.toBe(false);
        expect(await customersOf(2)).toHaveLength(1);
    });

    it('throws away a download that finishes after the till was signed out', async () => {
        serve([ada]);
        const answer = api.get.getMockImplementation();
        api.get.mockImplementation(async (url, options) => {
            if (url === '/customers/all') { localStorage.removeItem('pos_token'); await clearDeviceData(); }
            return answer(url, options);
        });

        await refreshCustomers(2);

        expect(await db.tillCustomers.count()).toBe(0);
        expect(customersAsOf(2)).toBeNull();
    });
});

describe('finding them', () => {
    it.each([
        [{ name: 'obi' }, [1]], [{ name: 'ade bola' }, [2]], [{ phone: '+234803' }, [1]], [{ phone: '0001' }, [2]],
        [{ email: 'ADA@' }, [1]], [{ name: 'ada', phone: '0805' }, []], [{ name: 'a' }, [1, 2]],
    ])('%o', (typed, ids) => {
        expect(searchCustomers([bola, ada], typed).map((r) => r.id)).toEqual(ids);
    });

    it('remembers who was served here, even across getting a server id', async () => {
        setOnline(false);
        const { customer } = await addCustomer(2, { name: 'Chidi', phone: '08050000009' });
        await noteCustomerSale(2, customer, { total: 700, payment_method: 'debt', completed_at: '2026-12-30T10:00:00Z' });

        expect((await db.tillCustomers.get(customer.key))).toMatchObject({ amount_owed: 700, visits: 1, total_spent: 700 });

        const known = { ...bola, key: 's:5', id: 5, client_ref: customer.client_ref };
        expect(recentCustomers([known], 2)).toEqual([known]);
        expect(recentCustomers([known], 3)).toEqual([]);
        expect(topSpenders([ada, bola, { ...ada, total_spent: 0 }]).map((r) => r.id)).toEqual([2, 1]);
    });
});

describe('adding one', () => {
    it('with no signal saves here, then goes up once and takes its server id', async () => {
        setOnline(false);
        const { customer, existing } = await addCustomer(2, { name: ' Chidi ', phone: '+234 805 000 0009', email: '' });

        expect(existing).toBe(false);
        expect(customer).toMatchObject({ id: null, name: 'Chidi', phone: '08050000009', email: null, pending: 1 });
        expect(api.post).not.toHaveBeenCalled();

        setOnline(true);
        api.post.mockResolvedValue({ status: 201, data: { ...bola, id: 5, name: 'Chidi', phone: '08050000009', client_ref: customer.client_ref } });
        await pushNewCustomers(2);
        await pushNewCustomers(2);

        expect(api.post).toHaveBeenCalledTimes(1);
        expect((await customersOf(2)).map((r) => [r.key, r.pending])).toEqual([['s:5', 0]]);
    });

    it.each(['2348031234567', '+2348031234567', '0803 123 4567'])('finds the customer who already has %s', async (phone) => {
        serve([ada]);
        await refreshCustomers(2);
        setOnline(false);

        const { customer, existing } = await addCustomer(2, { name: 'Somebody', phone });

        expect(existing).toBe(true);
        expect(customer.id).toBe(1);
        expect(await customersOf(2)).toHaveLength(1);
    });

    it('takes the server\'s customer when another till already added that number', async () => {
        api.post.mockResolvedValue({ status: 200, data: ada });

        const { customer, existing } = await addCustomer(2, { name: 'ada', phone: '08031234567' });

        expect([customer.id, customer.name, existing]).toEqual([1, 'Ada Obi', true]);
        expect(await customersOf(2)).toHaveLength(1);
    });

    it('is still saved when the signal drops half way, and explains a refusal', async () => {
        api.post.mockRejectedValueOnce(new Error('timeout'));
        expect((await addCustomer(2, { name: 'Chidi', phone: '08050000009' })).customer.pending).toBe(1);

        api.post.mockRejectedValueOnce(refused(422, { errors: { email: ['That email is not valid.'] } }));
        await expect(addCustomer(2, { name: 'Efe', phone: '08050000010', email: 'e@x.y' })).rejects.toThrow('That email is not valid.');
        expect(await customersOf(2)).toHaveLength(1);

        await expect(addCustomer(2, { name: '', phone: '08050000011' })).rejects.toThrow('name');
        await expect(addCustomer(2, { name: 'X', phone: '12' })).rejects.toThrow('11-digit');
    });

    it('sends a correction made before they went up, after them', async () => {
        setOnline(false);
        const { customer } = await addCustomer(2, { name: 'Chidy', phone: '08050000009' });
        await updateCustomer(customer, { name: 'Chidi', phone: '08050000009' });

        setOnline(true);
        const row = { ...bola, id: 5, name: 'Chidy', client_ref: customer.client_ref };
        api.post.mockResolvedValue({ status: 200, data: row });
        api.patch.mockResolvedValue({ data: { ...row, name: 'Chidi' } });
        await pushNewCustomers(2);

        expect(api.patch).toHaveBeenCalledWith('/customers/5', { name: 'Chidi', phone: '08050000009', email: null });
        expect((await customersOf(2)).map((r) => r.name)).toEqual(['Chidi']);
    });

    it('will not move a customer onto somebody else\'s number, nor pretend to save offline', async () => {
        serve([ada, bola]);
        await refreshCustomers(2);

        await expect(updateCustomer(ada, { name: 'Ada', phone: '+2348050000001' })).rejects.toThrow('That number belongs to Bola Ade.');
        api.patch.mockRejectedValue(new Error('Network Error'));
        await expect(updateCustomer(ada, { name: 'Ada', phone: '08031234567' })).rejects.toThrow('No connection');
        expect((await db.tillCustomers.get('s:1')).name).toBe('Ada Obi');
    });
});

describe('signing out', () => {
    const sale = (extra) => ({
        vendor_id: 2, total: 1000, payment_method: 'cash', amount_tendered: 1000, change_given: 0,
        completed_at: new Date().toISOString(), items: [{ product_name: 'Coke' }], customer: { name: 'Ada Obi', phone: '08031234567' }, ...extra,
    });

    it('clears the customers and uploaded sales, keeps what is waiting, and leaves the count right', async () => {
        serve([ada]);
        await refreshCustomers(2);
        setOnline(false);
        await addCustomer(2, { name: 'Waiting', phone: '08050000009' });

        await recordSale(sale({ id: 10, offline_id: 'up', payment_method: 'split', amount_tendered: 1000, payments: [{ method: 'cash', amount: 400, reference: null }, { method: 'card', amount: 600, reference: 'x' }] }), 40);
        await recordSale(sale({ id: 11, offline_id: 'up2' }), 40);
        await recordSale(sale({ offline_id: 'waiting' }), 40);
        await db.offlineSales.bulkAdd([
            { offline_id: 'up', synced: 1, customer: { name: 'Ada Obi' } }, { offline_id: 'waiting', synced: 0, customer: { name: 'Ada Obi' } },
        ]);

        const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Lagos' }).format(new Date());
        const before = computeExpectation(await dayRows(40, today));
        expect(before.context.sales_count).toBe(3);

        await clearDeviceData();

        expect((await customersOf(2)).map((r) => r.name)).toEqual(['Waiting']);
        expect((await db.offlineSales.toArray()).map((r) => r.offline_id)).toEqual(['waiting']);
        expect((await localSales(40, 2)).map((r) => r.offline_id)).toEqual(['waiting']);
        const uploaded = (await db.sales.toArray()).filter((r) => r.synced === 1);
        expect(JSON.stringify(uploaded)).not.toMatch(/Ada|0803|Coke/);
        expect(computeExpectation(await dayRows(40, today))).toEqual(before);
    });

    it('shows a cashier who works in two shops only this shop\'s sales', async () => {
        await recordSale(sale({ id: 10 }), 40);
        await recordSale(sale({ id: 11, vendor_id: 3 }), 40);

        expect((await localSales(40, 2)).map((r) => r.server_id)).toEqual([10]);
        expect((await localSales(40, 3)).map((r) => r.server_id)).toEqual([11]);
    });
});

it('gives a refused sale back with its customer', async () => {
    await db.offlineSales.add({ offline_id: 'no', synced: 0, sync_status: 'rejected', vendor_id: 2, customer_id: 1, customer: { client_ref: null, name: 'Ada Obi', phone: '08031234567' }, items: [] });

    expect((await takeBackRefusedSale('no')).customer).toMatchObject({ id: 1, name: 'Ada Obi', phone: '08031234567' });
});

it('upgrades a till from before: sales learn their shop, and the old list goes', async () => {
    db.close();
    await Dexie.delete('GadgetPlugPOS');
    const old = new Dexie('GadgetPlugPOS');
    old.version(6).stores({ customers: 'id, vendor_id, name, phone', offlineSales: '++id, offline_id, synced, completed_at', sales: '++id, cashier_id, completed_at, reference, offline_id, server_id' });
    await old.table('customers').add({ id: 1, name: 'Ada' });
    await old.table('offlineSales').add({ offline_id: 'a', vendor_id: 7, synced: 0 });
    await old.table('sales').bulkAdd([{ cashier_id: 40, offline_id: 'a' }, { cashier_id: 40, offline_id: 'b' }]);
    old.close();

    await db.open();

    expect((await db.sales.toArray()).map((r) => r.vendor_id)).toEqual([7, 2]);
    expect(db.tables.map((t) => t.name)).not.toContain('customers');
    expect(await db.offlineSales.count()).toBe(1);
});
