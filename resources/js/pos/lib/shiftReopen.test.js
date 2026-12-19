import 'fake-indexeddb/auto';
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('./api', () => ({ default: { get: vi.fn(), post: vi.fn() } }));

import api from './api';
import { db } from './db';
import {
    adoptServerReopen,
    businessDate,
    closeShift,
    markCloseSynced,
    markOpenSynced,
    openShift,
    shiftFor,
} from './shift';

const CASHIER = 7;
const VENDOR = 1;

beforeEach(async () => {
    await db.shifts.clear();
    localStorage.clear();
    api.get.mockReset();
});

/** A day opened, counted and taken by the server — what a manager can reopen. */
async function finishedDay({ closeSynced = true } = {}) {
    const opened = await openShift({ cashierId: CASHIER, vendorId: VENDOR, openingFloat: 20000 });
    await markOpenSynced(opened.id, { id: 55 });
    await closeShift(opened.id, {
        countedCash: 97000,
        countedTerminal: 4000,
        expectation: { expectedCash: 100000, expectedTerminal: 4000 },
    });

    if (closeSynced) await markCloseSynced(opened.id);

    return shiftFor(CASHIER);
}

const serverSays = (session) => api.get.mockResolvedValue({
    data: { business_date: businessDate(), session },
});

describe('a day reopened by a manager', () => {
    it('goes back to trading on this till, same float, ready for a fresh count', async () => {
        const shift = await finishedDay();
        serverSays({ id: 55, status: 'open', reopen_reason: 'Ended by mistake', reopened_at: '2026-12-20T13:00:00Z' });

        expect(await adoptServerReopen(shift, VENDOR)).toBe(true);

        const row = await shiftFor(CASHIER);
        expect(row.status).toBe('open');
        expect(row.opening_float).toBe(20000);
        expect(row.server_id).toBe(55);
        expect(row.open_synced).toBe(1);
        expect(row.counted_cash).toBeNull();
        expect(row.local_expected_cash).toBeNull();
        // A new close must be a new count, not a replay of the one set aside.
        expect(row.close_key).toBeNull();
        expect(row.close_synced).toBe(0);
        expect(row.reopen_reason).toBe('Ended by mistake');
        expect(JSON.parse(localStorage.getItem('pos_session')).id).toBe(55);
    });

    it('takes a fresh key when the day is closed again', async () => {
        const shift = await finishedDay();
        const firstKey = shift.close_key;
        serverSays({ id: 55, status: 'open' });
        await adoptServerReopen(shift, VENDOR);

        const again = await closeShift(shift.id, { countedCash: 150000, countedTerminal: 4000 });

        expect(again.status).toBe('pending_review');
        expect(again.close_key).toBeTruthy();
        expect(again.close_key).not.toBe(firstKey);
    });

    it('stays finished while the server still has the day counted', async () => {
        const shift = await finishedDay();
        // openFor only returns open sessions, so a counted day comes back empty.
        serverSays(null);

        expect(await adoptServerReopen(shift, VENDOR)).toBe(false);
        expect((await shiftFor(CASHIER)).status).toBe('pending_review');
    });

    it('never throws away a count the server has not received yet', async () => {
        // Before the close lands, the server's day is open simply because the
        // count is still on its way. That is not a reopen.
        const shift = await finishedDay({ closeSynced: false });
        serverSays({ id: 55, status: 'open' });

        expect(await adoptServerReopen(shift, VENDOR)).toBe(false);
        expect(api.get).not.toHaveBeenCalled();
        expect((await shiftFor(CASHIER)).counted_cash).toBe(97000);
    });

    it('ignores an open session that is not this day', async () => {
        const shift = await finishedDay();
        serverSays({ id: 99, status: 'open' });

        expect(await adoptServerReopen(shift, VENDOR)).toBe(false);
        expect((await shiftFor(CASHIER)).status).toBe('pending_review');
    });

    it('stays put when the server cannot be reached', async () => {
        const shift = await finishedDay();
        api.get.mockRejectedValue(new Error('offline'));

        expect(await adoptServerReopen(shift, VENDOR)).toBe(false);
        expect((await shiftFor(CASHIER)).status).toBe('pending_review');
    });
});
