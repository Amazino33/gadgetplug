import 'fake-indexeddb/auto';
import { cleanup, renderHook, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import api from '../lib/api';
import { db } from '../lib/db';
import { resetTillState } from '../lib/tillState';
import { useSync } from './useSync';

vi.mock('../lib/api', () => ({ default: { get: vi.fn(async () => { throw new Error('none'); }), post: vi.fn() } }));

const queued = (over = {}) => ({ offline_id: 'a', synced: 0, vendor_id: 2, cashier_id: 7, cashier_name: 'Ada', total: 100, items: [], ...over });
const online = (value) => Object.defineProperty(navigator, 'onLine', { configurable: true, value });

let answer;
beforeEach(async () => {
    online(true);
    resetTillState();
    await db.offlineSales.clear();
    api.post.mockReset().mockImplementation(async (url, body) => (url === '/sync'
        ? { data: { results: body.sales.map((s) => ({ offline_id: s.offline_id, ...answer })) } }
        : { data: {} }));
});
afterEach(() => { cleanup(); online(true); });

const run = () => {
    const onStuck = vi.fn();
    renderHook(() => useSync(2, 7, onStuck));
    return onStuck;
};
const last = (fn) => fn.mock.calls.at(-1)?.[0];

it('puts a refused sale on the stuck list, with why', async () => {
    answer = { status: 'error', code: 'insufficient_stock', message: 'Insufficient stock for product: Milk' };
    await db.offlineSales.add(queued());

    const onStuck = run();

    await waitFor(() => expect(last(onStuck)).toHaveLength(1));
    expect(last(onStuck)[0]).toMatchObject({ offline_id: 'a', sync_code: 'insufficient_stock', cashier_name: 'Ada' });
});

it('never sends the same sale twice at once', async () => {
    let finish;
    const sends = [];
    api.post.mockImplementation((url, body) => {
        if (url !== '/sync') return Promise.resolve({ data: {} });
        sends.push(body.sales.map((s) => s.offline_id));
        return new Promise((resolve) => {
            finish = () => resolve({ data: { results: body.sales.map((s) => ({ offline_id: s.offline_id, status: 'synced', id: 1 })) } });
        });
    });
    await db.offlineSales.add(queued());

    const { result } = renderHook(() => useSync(2, 7, vi.fn()));
    await waitFor(() => expect(sends).toHaveLength(1));

    // Rung while the first is still on its way.
    await db.offlineSales.add(queued({ offline_id: 'b' }));
    const asked = [result.current.syncNow(), result.current.syncNow()];
    await new Promise((r) => setTimeout(r, 50));
    expect(sends).toEqual([['a']]);

    finish();
    await waitFor(() => expect(sends).toEqual([['a'], ['b']]));
    finish();
    await Promise.all(asked);
    expect((await db.offlineSales.toArray()).every((s) => s.synced === 1)).toBe(true);
});

it('does not bother anybody with a passing server problem', async () => {
    answer = { status: 'error', code: 'server_problem', message: 'x' };
    await db.offlineSales.add(queued());

    const onStuck = run();

    await waitFor(async () => expect((await db.offlineSales.toArray())[0].retry_count).toBe(1));
    await waitFor(() => expect(last(onStuck)).toEqual([]));
});

it('shows the stuck list on a till opened with no signal', async () => {
    online(false);
    await db.offlineSales.bulkAdd([queued({ sync_status: 'rejected' }), queued({ offline_id: 'b', sync_status: 'returned' })]);

    const onStuck = run();

    await waitFor(() => expect(last(onStuck)?.map((s) => s.offline_id)).toEqual(['a']));
    expect(api.post).not.toHaveBeenCalled();
});
