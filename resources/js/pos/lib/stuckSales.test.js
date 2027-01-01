import 'fake-indexeddb/auto';
import { beforeEach, describe, expect, it } from 'vitest';
import { db } from './db';
import { groupStuck, messageOf, reasonOf, refusedRows, requestRetry, retryOutcome, takeUpRequestedRetries } from './stuckSales';
import { afterServerProblem, salesToSync, SERVER_RETRY_MS } from './syncQueue';

const stuck = (over = {}) => ({
    offline_id: 'a', synced: 0, sync_status: 'rejected', sync_code: 'insufficient_stock', cashier_id: 7,
    vendor_id: 2, total: 1000, items: [{ product_name: 'Peak Milk', quantity: 2 }], ...over,
});

beforeEach(async () => { await Promise.all([db.offlineSales.clear(), db.sales.clear()]); });

describe('why a sale is stuck', () => {
    it('goes by the code the server sent', () => {
        expect(reasonOf(stuck({ sync_code: 'below_floor' }))).toBe('below_floor');
    });

    it.each([
        ['Insufficient stock for product: Coke 50cl', 'error', 'insufficient_stock'],
        ['Peak Milk cannot go below ₦500 each.', 'rejected', 'below_floor'],
        ['That discount takes this sale below ₦500, the lowest these items can go.', 'rejected', 'below_floor'],
        ['You work in more than one branch. Sign out of the till and sign in again, choosing the branch you are in.', 'rejected', 'branch'],
        ['You are not assigned to any branch of this business, so the till cannot tell whose stock to use.', 'rejected', 'branch'],
        ['This sale was rung at Ikeja, which you are not assigned to. It will sync when someone from that branch signs in on this till.', 'rejected', 'branch'],
        ['This sale was rung by another cashier. It will sync when they sign in on this till.', 'rejected', 'other_cashier'],
        ['SQLSTATE[40001]: Deadlock found', 'error', 'server_problem'],
        ['The payments on this sale do not add up to its total.', 'rejected', 'refused'],
    ])('reads one stuck before codes were sent: %s', (sync_error, sync_status, reason) => {
        expect(reasonOf(stuck({ sync_code: undefined, sync_error, sync_status }))).toBe(reason);
    });

    it('never shows a cashier a technical message', () => {
        expect(messageOf(stuck({ sync_code: undefined, sync_status: 'error', sync_error: 'SQLSTATE[40001]' }))).not.toContain('SQLSTATE');
    });

    it('groups them by reason with what each group is worth', () => {
        const groups = groupStuck([stuck(), stuck({ sync_code: 'below_floor' }), stuck({ total: 500 })]);

        expect(groups.map((g) => [g.reason, g.sales.length, g.total])).toEqual([['insufficient_stock', 2, 1500], ['below_floor', 1, 1000]]);
    });
});

describe('asking for a retry', () => {
    it("sends the cashier's own and keeps another's on the list until they sign in", async () => {
        const [mine, theirs] = await db.offlineSales.bulkAdd([stuck(), stuck({ offline_id: 'b', cashier_id: 9 })], { allKeys: true });

        await requestRetry(await db.offlineSales.toArray(), 7);

        expect(salesToSync(await db.offlineSales.toArray(), 7).map((s) => s.id)).toEqual([mine]);
        expect((await refusedRows()).map((s) => s.id)).toEqual([theirs]);

        // Still not while this cashier is the one signed in.
        await takeUpRequestedRetries(7);
        expect((await refusedRows()).map((s) => s.id)).toEqual([theirs]);

        await takeUpRequestedRetries(9);
        expect(await refusedRows()).toEqual([]);
        expect(salesToSync(await db.offlineSales.toArray(), 9).map((s) => s.id)).toEqual([theirs]);
    });

    it('leaves alone one that has gone up or is back in the cart', async () => {
        await db.offlineSales.bulkAdd([stuck({ synced: 1 }), stuck({ offline_id: 'b', sync_status: 'returned' })]);
        const before = await db.offlineSales.toArray();

        await requestRetry(before, 7);

        expect(await db.offlineSales.toArray()).toEqual(before);
    });

    it('says what became of them', async () => {
        const ids = await db.offlineSales.bulkAdd([stuck({ synced: 1 }), stuck(), stuck({ sync_status: undefined })], { allKeys: true });

        expect(await retryOutcome(ids)).toEqual({ sent: 1, stuck: 1, waiting: 1 });
    });
});

describe('a server problem', () => {
    const result = { code: 'server_problem', message: 'The server had a problem saving this sale.' };

    it('is tried again by itself, further apart each time, then shown to a person', () => {
        let sale = { offline_id: 'a', synced: 0, cashier_id: 7 };
        let now = 0;

        for (const wait of SERVER_RETRY_MS) {
            sale = { ...sale, ...afterServerProblem(sale, result, now) };
            expect(sale.sync_status).toBeUndefined();
            expect(salesToSync([sale], 7, now + wait - 1)).toEqual([]);
            now += wait;
            expect(salesToSync([sale], 7, now)).toHaveLength(1);
        }

        sale = { ...sale, ...afterServerProblem(sale, result, now) };
        expect(sale).toMatchObject({ sync_status: 'error', sync_code: 'server_problem' });
        expect(salesToSync([sale], 7, now + 1e9)).toEqual([]);
    });
});

describe('who rang it', () => {
    it('names the cashier from the till history when the queue does not', async () => {
        await db.offlineSales.add(stuck());
        await db.sales.add({ offline_id: 'a', cashier_id: 7, cashier_name: 'Ada Obi' });

        expect((await refusedRows())[0].cashier_name).toBe('Ada Obi');
    });
});
