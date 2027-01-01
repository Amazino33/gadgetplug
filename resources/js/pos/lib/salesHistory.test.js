import 'fake-indexeddb/auto';
import { beforeEach, describe, expect, it } from 'vitest';
import { db } from './db';
import {
    cacheReceipt,
    cachedReceipt,
    localSales,
    markSaleSynced,
    mergeSales,
    pruneOldSales,
    recordSale,
    RETENTION_DAYS,
    putBackOrphanedReturns,
    putBackReturnedSale,
    refusedSales,
    settleReturnedSale,
    takeBackRefusedSale,
} from './salesHistory';

const daysAgo = (n) => new Date(Date.now() - n * 24 * 60 * 60 * 1000).toISOString();

const aSale = (over = {}) => ({
    id: null,
    reference: null,
    offline_id: null,
    completed_at: new Date().toISOString(),
    total: 1000,
    payment_method: 'cash',
    items: [{ product_id: 1, quantity: 1 }],
    ...over,
});

beforeEach(async () => {
    await db.sales.clear();
});

describe('recording what the till sold', () => {
    it('records a sale that reached the server, marked synced', async () => {
        await recordSale(aSale({ id: 42, reference: 'POS-ABC' }), 7);

        const [row] = await localSales(7);

        expect(row.server_id).toBe(42);
        expect(row.reference).toBe('POS-ABC');
        expect(row.synced).toBe(1);
    });

    it('records a queued sale as unsynced, with only its offline id', async () => {
        await recordSale(aSale({ offline_id: 'off-1' }), 7);

        const [row] = await localSales(7);

        expect(row.server_id).toBeNull();
        expect(row.offline_id).toBe('off-1');
        expect(row.synced).toBe(0);
    });

    it('fills in the server identity once a queued sale uploads', async () => {
        await recordSale(aSale({ offline_id: 'off-1' }), 7);

        await markSaleSynced('off-1', { id: 99, reference: 'POS-XYZ' });

        const [row] = await localSales(7);

        expect(row.server_id).toBe(99);
        expect(row.reference).toBe('POS-XYZ');
        expect(row.synced).toBe(1);
    });

    it('ignores a sale with no cashier rather than storing it unattributed', async () => {
        await recordSale(aSale({ id: 1 }), null);

        expect(await db.sales.count()).toBe(0);
    });
});

describe('whose sales a cashier sees', () => {
    it('returns only the signed-in cashier, though the table survives logout', async () => {
        await recordSale(aSale({ id: 1 }), 7);
        await recordSale(aSale({ id: 2 }), 8);

        const mine = await localSales(7);

        expect(mine).toHaveLength(1);
        expect(mine[0].server_id).toBe(1);
    });

    it('gives a cashier their history back after logging out and in', async () => {
        await recordSale(aSale({ id: 1 }), 7);

        // Logout clears products and settings; sales are deliberately left.
        await db.products.clear();

        expect(await localSales(7)).toHaveLength(1);
    });

    it('orders newest first', async () => {
        await recordSale(aSale({ id: 1, completed_at: daysAgo(2) }), 7);
        await recordSale(aSale({ id: 2, completed_at: daysAgo(0) }), 7);

        expect((await localSales(7)).map((s) => s.server_id)).toEqual([2, 1]);
    });
});

describe('merging the device with the server', () => {
    it('lets the server win, so a voided sale stops reading as completed', () => {
        const local = [{ server_id: 5, reference: 'POS-5', status: 'completed', total: 1000, synced: 1 }];
        const server = [{ id: 5, reference: 'POS-5', status: 'voided', total: 1000 }];

        const merged = mergeSales(local, server);

        expect(merged).toHaveLength(1);
        expect(merged[0].status).toBe('voided');
    });

    it('keeps a local sale the server has not seen, and flags it as pending', () => {
        const local = [{ server_id: null, reference: null, offline_id: 'off-1', completed_at: daysAgo(0), status: 'completed', synced: 0 }];

        const merged = mergeSales(local, []);

        expect(merged).toHaveLength(1);
        expect(merged[0].pending_sync).toBe(true);
    });

    it('does not show a synced sale twice when both copies are present', () => {
        const local = [{ server_id: 9, reference: 'POS-9', completed_at: daysAgo(0), synced: 1 }];
        const server = [{ id: 9, reference: 'POS-9', completed_at: daysAgo(0) }];

        expect(mergeSales(local, server)).toHaveLength(1);
    });

    it('matches on reference when the local row never learned its server id', () => {
        const local = [{ server_id: null, reference: 'POS-7', completed_at: daysAgo(0), synced: 1 }];
        const server = [{ id: 7, reference: 'POS-7', completed_at: daysAgo(0) }];

        expect(mergeSales(local, server)).toHaveLength(1);
    });

    it('returns everything newest first regardless of which side it came from', () => {
        const local = [{ server_id: null, offline_id: 'off-1', completed_at: daysAgo(1), synced: 0 }];
        const server = [{ id: 2, reference: 'POS-2', completed_at: daysAgo(3) }];

        const merged = mergeSales(local, server);

        expect(merged[0].completed_at).toBe(local[0].completed_at);
    });
});

describe('the retention window', () => {
    it('drops sales past the window and keeps the rest', async () => {
        await recordSale(aSale({ id: 1, completed_at: daysAgo(RETENTION_DAYS + 1) }), 7);
        await recordSale(aSale({ id: 2, completed_at: daysAgo(1) }), 7);

        const removed = await pruneOldSales();

        expect(removed).toBe(1);
        expect((await localSales(7)).map((s) => s.server_id)).toEqual([2]);
    });

    it('keeps a sale sitting exactly inside the window', async () => {
        await recordSale(aSale({ id: 1, completed_at: daysAgo(RETENTION_DAYS - 1) }), 7);

        expect(await pruneOldSales()).toBe(0);
    });

    it('prunes every cashier, not only the one signed in', async () => {
        await recordSale(aSale({ id: 1, completed_at: daysAgo(RETENTION_DAYS + 2) }), 7);
        await recordSale(aSale({ id: 2, completed_at: daysAgo(RETENTION_DAYS + 2) }), 8);

        // A device shared by staff who have since left would otherwise keep
        // their rows for ever, because no prune ever runs under their id.
        expect(await pruneOldSales()).toBe(2);
        expect(await db.sales.count()).toBe(0);
    });
});

describe('the receipt kept on the device', () => {
    it('stores the fetched document against its sale', async () => {
        await recordSale(aSale({ id: 31, reference: 'POS-31' }), 7);

        await cacheReceipt(31, '<html>receipt</html>');

        expect(await cachedReceipt(31)).toBe('<html>receipt</html>');
    });

    it('returns nothing for a sale this device never printed', async () => {
        await recordSale(aSale({ id: 32, reference: 'POS-32' }), 7);

        expect(await cachedReceipt(32)).toBeNull();
    });

    it('returns nothing when there is no sale id to look up', async () => {
        expect(await cachedReceipt(null)).toBeNull();
    });

    it('refuses to store an empty document over a good one', async () => {
        await recordSale(aSale({ id: 33 }), 7);
        await cacheReceipt(33, '<html>good</html>');

        await cacheReceipt(33, '');

        expect(await cachedReceipt(33)).toBe('<html>good</html>');
    });

    it('goes when its sale ages out, so receipts cannot outlive the window', async () => {
        await recordSale(aSale({ id: 34, completed_at: daysAgo(RETENTION_DAYS + 1) }), 7);
        await cacheReceipt(34, '<html>old</html>');

        await pruneOldSales();

        expect(await cachedReceipt(34)).toBeNull();
    });

    it('survives a queued sale being reconciled with its server id', async () => {
        await recordSale(aSale({ offline_id: 'off-9' }), 7);
        await markSaleSynced('off-9', { id: 90, reference: 'POS-90' });

        await cacheReceipt(90, '<html>synced</html>');

        expect(await cachedReceipt(90)).toBe('<html>synced</html>');
    });
});

describe('what a reprint needs, kept on the device', () => {
    // These were not stored before, which did not show while the offline print
    // was the screen modal — it had no tender or change line to leave blank.
    // Now the till builds the real 80mm document, so a reprint with no
    // connection would come out missing exactly the figures a customer comes
    // back to argue about.
    it('keeps the tender, the change and the split breakdown', async () => {
        await recordSale(aSale({
            offline_id: 'off-9',
            amount_tendered: 5000,
            change_given: 1200,
            payments: [{ method: 'cash', amount: 3800, reference: null }],
            bank_transfer_reference: 'TRF-7',
        }), 7);

        const row = await db.sales.where('offline_id').equals('off-9').first();

        expect(row.amount_tendered).toBe(5000);
        expect(row.change_given).toBe(1200);
        expect(row.payments).toEqual([{ method: 'cash', amount: 3800, reference: null }]);
        expect(row.bank_transfer_reference).toBe('TRF-7');
    });

    it('keeps the cashier and the VAT rate the sale was rung at', async () => {
        await recordSale(aSale({ offline_id: 'off-10', cashier_name: 'Ada Okafor', vat_rate: 5, vat_enabled: true }), 7);

        const row = await db.sales.where('offline_id').equals('off-10').first();

        expect(row.cashier_name).toBe('Ada Okafor');
        expect(row.vat_rate).toBe(5);
        expect(row.vat_enabled).toBe(true);
    });

    it('keeps the customer by name and phone only, never a balance', async () => {
        await recordSale(aSale({
            offline_id: 'off-11',
            customer: { id: 3, name: 'Chike Buyer', phone: '08031234567', balance: 45000 },
        }), 7);

        const row = await db.sales.where('offline_id').equals('off-11').first();

        // A stale figure about money owed is worse than no figure at all.
        expect(row.customer).toEqual({ name: 'Chike Buyer', phone: '08031234567' });
    });

    it('records a walk-in with no customer at all', async () => {
        await recordSale(aSale({ offline_id: 'off-12' }), 7);

        const row = await db.sales.where('offline_id').equals('off-12').first();

        expect(row.customer).toBeNull();
        expect(row.amount_tendered).toBeNull();
    });
});

describe('taking back a refused sale', () => {
    beforeEach(async () => {
        await db.offlineSales.clear();
        await db.products.clear();
    });

    const queued = (over = {}) => ({
        offline_id: 'watch', synced: 0, completed_at: '2026-09-30T16:49:57.000Z',
        items: [{ product_id: 7, product_name: 'Smart Watch Storm Ultra', unit_price: 24000, quantity: 13500 }],
        ...over,
    });

    it('hands a refused sale back for the cart, and keeps it until it is rung again', async () => {
        await db.products.add({ id: 7, name: 'Smart Watch Storm Ultra', price: 24000 });
        await db.offlineSales.add(queued({ sync_status: 'error', sync_error: 'Insufficient stock' }));
        await recordSale(aSale({ offline_id: 'watch' }), 1);

        const taken = await takeBackRefusedSale('watch');

        expect(taken.lines).toHaveLength(1);
        // Rung again at the time the goods actually left.
        expect(taken.completedAt).toBe('2026-09-30T16:49:57.000Z');
        expect(taken.offlineId).toBe('watch');

        // Still here, and not to be handed out a second time.
        expect((await db.offlineSales.toArray())[0].sync_status).toBe('returned');
        expect(await db.sales.count()).toBe(1);
        expect(await takeBackRefusedSale('watch')).toBeNull();

        await settleReturnedSale('watch');

        expect(await db.offlineSales.count()).toBe(0);
        expect(await db.sales.count()).toBe(0);
    });

    it('goes back on the stuck list as it was when the cart is cleared', async () => {
        await db.offlineSales.add(queued({ sync_status: 'error', sync_error: 'Insufficient stock' }));
        await takeBackRefusedSale('watch');

        expect(await putBackReturnedSale('watch')).toBe(true);
        expect((await db.offlineSales.toArray())[0]).toMatchObject({ sync_status: 'error', sync_error: 'Insufficient stock' });
        expect((await db.offlineSales.toArray())[0]).not.toHaveProperty('returned_from');

        // Nothing to put back once it has been rung again, and a sale that was
        // never sent back is not this function's to remove.
        await settleReturnedSale('watch');
        expect(await db.offlineSales.count()).toBe(1);
        expect(await putBackReturnedSale('gone')).toBe(false);
    });

    it('puts back a sale whose cart is gone, but not the one still in the cart', async () => {
        await db.offlineSales.bulkAdd([
            queued({ sync_status: 'rejected' }),
            queued({ offline_id: 'lost', sync_status: 'rejected' }),
        ]);
        await takeBackRefusedSale('watch');
        await takeBackRefusedSale('lost');

        await putBackOrphanedReturns('watch');

        const now = Object.fromEntries((await db.offlineSales.toArray()).map((row) => [row.offline_id, row.sync_status]));
        expect(now).toEqual({ watch: 'returned', lost: 'rejected' });
    });

    it('never takes back a sale that is only waiting to upload', async () => {
        // It may be in flight. Ringing it again would record it twice.
        await db.offlineSales.add(queued());

        expect(await takeBackRefusedSale('watch')).toBeNull();
        expect(await db.offlineSales.count()).toBe(1);
    });

    it('lists refusal reasons by offline id', async () => {
        await db.offlineSales.bulkAdd([
            queued({ sync_status: 'rejected', sync_error: 'Insufficient stock' }),
            queued({ offline_id: 'fine' }),
        ]);

        const refused = await refusedSales();

        expect([...refused.keys()]).toEqual(['watch']);
        expect(refused.get('watch')).toBe('Insufficient stock');
    });
});
