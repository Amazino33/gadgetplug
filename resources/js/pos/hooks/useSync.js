import { useEffect, useRef, useState } from 'react';
import { db } from '../lib/db';
import api from '../lib/api';
import { fetchCatalogue, fetchCatalogueChanges, planCatalogueChanges } from '../lib/catalogue';
import { replaceSearchIndex, upsertSearchIndex, removeFromSearchIndex } from '../lib/searchIndex';
import { isNewerBuild } from '../lib/build';

/** How often the till asks for catalogue changes on its own. */
export const CATALOGUE_CHECK_MS = 10 * 60_000;
import { syncHeldSales } from '../lib/heldSales';
import { markSaleSynced } from '../lib/salesHistory';
import { afterServerProblem, isReturned, salesToSync } from '../lib/syncQueue';
import { refusedRows, takeUpRequestedRetries } from '../lib/stuckSales';
import { pushNewCustomers, refreshCustomers } from '../lib/customers';
import { reportTillState } from '../lib/tillState';
import { markPickingPaymentSynced, pendingPickingPayments, prunePickingPayments } from '../lib/pickings';
import {
    applyServerShift, clearSyncFailure, closeMustWait, detachFromWrongDay,
    markCloseSynced, markOpenSynced, noteSyncFailure, pendingShifts,
    STATUS_PENDING_REVIEW,
} from '../lib/shift';

/** The server's answer to a count sent against another day's session. */
const WRONG_DAY = 'session_wrong_day';

/**
 * Background sync: every 30s, push any unsynced IndexedDB sales to the server.
 * A genuine network failure retries next cycle. A sale the server actually
 * rejected (insufficient stock, price below floor, etc.) is NOT retried
 * blindly forever — it's marked and reported via onStuckSalesChange so a
 * human can see it and fix the underlying cause. One the server merely failed
 * to save is sent again by itself a few times first.
 */
export function useSync(vendorId, cashierId, onStuckSalesChange) {
    const timerRef = useRef(null);
    const catalogueTimerRef = useRef(null);
    const syncLineRef = useRef({ running: null, next: null });
    // The catalogue now loads after sign-in rather than during it, so the till
    // says when it is still arriving; and one load at a time, since a few
    // thousand products take a moment and a timer tick can land mid-way.
    const [catalogueLoading, setCatalogueLoading] = useState(false);
    const catalogueBusyRef = useRef(false);
    // The server's time of the last catalogue check; changes are asked for
    // from here. Null until a full download has succeeded.
    const cursorRef = useRef(null);
    // A newer till bundle is on the server; the cashier reloads when free.
    const [updateReady, setUpdateReady] = useState(false);

    const reportStuck = async () => {
        if (!onStuckSalesChange) return;
        // One sent back to the cart is on the screen already.
        onStuckSalesChange((await refusedRows()).filter((s) => !isReturned(s)));
    };

    const sendEverything = async () => {
        if (!vendorId) return;

        // With no signal there is nothing to send, but the list must still be
        // right: a till opened offline has stuck sales too.
        if (!navigator.onLine) return reportStuck();

        await takeUpRequestedRetries(cashierId);

        const unsyncedSales = await db.offlineSales
            .where('synced').equals(0)
            .toArray();

        const pendingSales = salesToSync(unsyncedSales, cashierId);

        if (pendingSales.length > 0) {
            try {
                const { data } = await api.post('/sync', {
                    vendor_id: vendorId,
                    sales: pendingSales,
                });

                for (const result of data.results) {
                    const record = pendingSales.find((s) => s.offline_id === result.offline_id);
                    if (!record) continue;

                    if (result.status === 'synced' || result.status === 'duplicate') {
                        await db.offlineSales.update(record.id, { synced: 1 });
                        // The local history copy still knows this sale only by
                        // its offline id. Without the server id its receipt can
                        // never be fetched, and it would show twice once the
                        // server's own copy arrived beside it.
                        await markSaleSynced(record.offline_id, {
                            id: result.id ?? null,
                            reference: result.reference ?? null,
                            public_token: result.public_token ?? null,
                        });
                    } else if (result.status === 'error' && result.code === 'server_problem') {
                        await db.offlineSales.update(record.id, afterServerProblem(record, result));
                    } else if (result.status === 'rejected' || result.status === 'error') {
                        await db.offlineSales.update(record.id, {
                            sync_status: result.status,
                            sync_code: result.code,
                            sync_error: result.message,
                            retry_count: undefined,
                            retry_at: undefined,
                        });
                    }
                }
            } catch {
                // Network error — retry next cycle
            }
        }

        await reportStuck();

        // People added here with no signal. After the sales, which carry them
        // too: whichever arrives first, the server makes one customer.
        try { await pushNewCustomers(vendorId); } catch { /* next sync tries again */ }
        // What they have spent and owe has moved with those sales.
        if (pendingSales.some((s) => s.customer_id || s.customer)) refreshCustomers(vendorId);

        await syncPickingPayments();
        // Sales held, resumed or discarded here while offline.
        try { await syncHeldSales(vendorId, cashierId); } catch { /* next sync tries again */ }
        await syncShifts();

        // Whatever is still waiting on this till, for Stock Take's approval
        // screen. Every unsynced sale counts, the stuck ones included: they
        // happened, and the server has not heard of them.
        const stillWaiting = await db.offlineSales.where('synced').equals(0).toArray();
        await reportTillState(api, vendorId, stillWaiting);
    };

    /**
     * One send at a time. Two at once (the timer, and a sale just completed)
     * both carried the same waiting sale, and the slower was told the sale
     * already existed. Asked again while one is running, it runs once more
     * after it, so whoever asked waits for a send that has their sale in it.
     */
    const sync = () => {
        const line = syncLineRef.current;
        if (line.next) return line.next;

        const start = () => {
            line.next = null;
            return (line.running = sendEverything().finally(() => { line.running = null; }));
        };

        return line.running ? (line.next = line.running.then(start, start)) : start();
    };

    /**
     * The cashier's day: the float they opened with, and the counts they closed
     * with.
     *
     * Sent one shift at a time, each carrying the key it was created with, so a
     * request that went up but whose answer never came back is recognised on the
     * retry rather than opening a second day or posting a second count.
     *
     * The open is sent before the close, always: the server has nothing to
     * attach a count to otherwise. A shift that has not managed to open yet
     * therefore waits, rather than having its close rejected and marked refused.
     *
     * Sales go first (they are earlier in sync()), which matters: the server
     * computes what the drawer should hold from the sales it has, so a close
     * that overtook its own day's sales would be measured against a day that had
     * barely happened and would read as an enormous shortage. Going first is
     * not enough on its own — the upload can fail — so a close whose day still
     * has sales waiting stays on the device until they are through.
     */
    const syncShifts = async () => {
        const pending = await pendingShifts();
        const myPending = pending.filter((s) => s.cashier_id === cashierId);
        const unsyncedSales = await db.offlineSales.where('synced').equals(0).toArray();

        for (const shift of myPending) {
            if (shift.open_synced !== 1) {
                const opened = await pushOpen(shift);

                if (!opened) continue;
            }

            if (shift.status === STATUS_PENDING_REVIEW && shift.close_synced !== 1) {
                if (closeMustWait(shift, unsyncedSales)) continue;

                await pushClose(shift);
            }
        }
    };

    const pushOpen = async (shift) => {
        try {
            const { data } = await api.post('/sessions/open', {
                vendor_id: shift.vendor_id,
                opening_float: shift.opening_float,
                terminal_id: shift.terminal_id ?? undefined,
                // The day this shift was opened, which is not necessarily the
                // day this request gets through.
                business_date: shift.business_date,
                // Why earlier days were left uncounted, if the cashier was
                // asked this morning. Recorded once however often this replays.
                ...(shift.missing_day_reasons ? { missing_day_reasons: shift.missing_day_reasons } : {}),
                idempotency_key: shift.open_key,
            });

            await markOpenSynced(shift.id, data?.session);
            await clearSyncFailure(shift.id);

            return true;
        } catch (e) {
            const status = e?.response?.status;

            // 409 means the server already has this day closed. Nothing this
            // device can do will change that, and retrying for ever would only
            // hide it — so the local row adopts the server's copy and stops.
            if (status === 409) {
                await markOpenSynced(shift.id, e.response?.data?.session);
                await clearSyncFailure(shift.id);

                return true;
            }

            // 422 is a refusal the till cannot fix by asking again — no branch
            // assigned, most likely. Marked so it stops, and left visible.
            if (status === 422) {
                await db.shifts.update(shift.id, {
                    open_synced: 1,
                    sync_status: 'rejected',
                    sync_message: e?.response?.data?.message ?? null,
                });

                return false;
            }

            // Network, or the server having a bad moment. Backs off rather than
            // asking again in thirty seconds for the rest of the afternoon.
            await noteSyncFailure(shift.id);

            return false;
        }
    };

    const pushClose = async (shift) => {
        if (!shift.server_id) return;

        try {
            const { data } = await api.post(`/sessions/${shift.server_id}/close`, {
                vendor_id: shift.vendor_id,
                counted_cash: shift.counted_cash,
                counted_terminal: shift.counted_terminal,
                notes: shift.notes ?? undefined,
                idempotency_key: shift.close_key,
                business_date: shift.business_date,
            });

            // The authoritative figures, which replace this device's provisional
            // ones on screen. The server saw sales this till never did.
            await applyServerShift(shift.id, data?.session, data?.breakdown ?? null);
            await markCloseSynced(shift.id);
            await clearSyncFailure(shift.id);
        } catch (e) {
            const status = e?.response?.status;

            // The session this device was holding is another day's. Let go
            // of it and open this shift's own day next cycle, rather than
            // taking the other day's figures as this one's.
            if (status === 409 && e.response?.data?.code === WRONG_DAY) {
                await detachFromWrongDay(shift.id);

                return;
            }

            // Already closed there. Whatever the server holds is the record, so
            // take it rather than keep offering a second count.
            if (status === 409) {
                await applyServerShift(shift.id, e.response?.data?.session);
                await markCloseSynced(shift.id);
                await clearSyncFailure(shift.id);

                return;
            }

            // A refused count is not something the till can put right by
            // sending it again — the cashier is shown it instead.
            if (status === 422 || status === 404) {
                await db.shifts.update(shift.id, {
                    sync_status: 'rejected',
                    sync_message: e?.response?.data?.message ?? null,
                });

                return;
            }

            await noteSyncFailure(shift.id);
        }
    };

    /**
     * Money taken from pickers while the till was offline.
     *
     * Sent one at a time and carrying its own offline id: the server answers a
     * repeated id as a duplicate rather than an error, so a payment that went up
     * but whose answer never came back is settled once and marked here on the
     * retry, instead of being applied twice or retried for ever.
     */
    const syncPickingPayments = async () => {
        const pending = await pendingPickingPayments();

        for (const payment of pending) {
            try {
                const { data } = await api.post('/pickings/payment', {
                    vendor_id: payment.vendor_id,
                    picker_id: payment.picker_id,
                    amount: payment.amount,
                    item_ids: payment.item_ids,
                    payment_method: payment.payment_method ?? 'cash',
                    reference: payment.offline_id,
                });

                await markPickingPaymentSynced(payment.offline_id, data);
            } catch (e) {
                // A refusal is final — the money was understood and could not be
                // applied, so retrying forever would only hide it. Anything else
                // is a network problem and goes again next cycle.
                if (e?.response?.status === 422 || e?.response?.status === 404) {
                    await db.pickingPayments
                        .where('offline_id').equals(payment.offline_id)
                        .modify({ synced: 1, sync_status: 'rejected', sync_message: e?.response?.data?.message ?? null });
                }
            }
        }

        await prunePickingPayments();
    };

    /**
     * Pulls the branch catalogue down again.
     *
     * It was previously written once, at login, and never again — so a
     * product added or restocked during a shift did not exist as far as the
     * till was concerned until the cashier logged out and back in. Nobody
     * knows to do that, so the answer to "why can't I sell this?" was a
     * logout nobody thought to try.
     *
     * Replaced wholesale rather than merged: a product that has been
     * unpublished, moved to another branch or sold out has to leave the till
     * as surely as a new one has to arrive, and only the server knows which.
     * The swap happens in one transaction so a search running at that moment
     * cannot read a half-empty catalogue.
     */
    const refreshCatalogue = async () => {
        if (!navigator.onLine || !vendorId || catalogueBusyRef.current) return;

        catalogueBusyRef.current = true;
        setCatalogueLoading(true);

        try {
            // The cursor is taken BEFORE the download, so anything changed
            // while it runs is picked up by the next check rather than lost.
            // A server without the changes endpoint leaves it null, and the
            // till carries on downloading in full as it always did.
            let head = null;
            try { head = await fetchCatalogueChanges(vendorId); } catch { /* older server */ }

            // Paged: one request for thousands of products ran the server out
            // of memory, and this refresh then silently kept the old copy.
            const data = await fetchCatalogue(vendorId);

            if (!Array.isArray(data) || data.length === 0) return;

            await db.transaction('rw', db.products, async () => {
                await db.products.clear();
                await db.products.bulkPut(data);
            });

            // The search index follows the catalogue it was built from.
            replaceSearchIndex(data);

            cursorRef.current = head?.cursor ?? null;
            noteBuild(head?.build);
        } catch {
            // Offline or refused — the catalogue already on the device stays
            // exactly as it is, which is what keeps the till sellable.
        } finally {
            catalogueBusyRef.current = false;
            setCatalogueLoading(false);
        }
    };

    /**
     * Brings the device's catalogue up to date with only what changed.
     *
     * The timer and the refresh button both land here. With no cursor yet
     * (the first download failed, or the server is older) it falls back to a
     * full download. Resolves to what it did, for the button to say:
     * { changed, removed } counts, { full: true }, or null when it could not
     * check (offline, busy, refused).
     */
    const checkCatalogue = async () => {
        // The customers keep the same hours as the products. Not waited for:
        // the refresh button is asking about products.
        refreshCustomers(vendorId);

        if (!navigator.onLine || !vendorId || catalogueBusyRef.current) return null;

        if (cursorRef.current === null) {
            await refreshCatalogue();
            return cursorRef.current === null ? null : { full: true };
        }

        catalogueBusyRef.current = true;
        let reloadInFull = false;
        let result = null;

        try {
            const answer = await fetchCatalogueChanges(vendorId, cursorRef.current);
            noteBuild(answer.build);

            if (answer.full) {
                reloadInFull = true;
            } else {
                const { changed, removed } = planCatalogueChanges(answer);

                if (changed.length || removed.length) {
                    await db.transaction('rw', db.products, async () => {
                        if (removed.length) await db.products.bulkDelete(removed);
                        if (changed.length) await db.products.bulkPut(changed);
                    });
                    if (removed.length) removeFromSearchIndex(removed);
                    if (changed.length) upsertSearchIndex(changed);
                }

                cursorRef.current = answer.cursor;
                result = { changed: changed.length, removed: removed.length };

                // A product deleted outright is never reported as removed;
                // holding a different number of products than the server says
                // is how the till notices, and a full download settles it.
                if (typeof answer.total === 'number' && await db.products.count() !== answer.total) {
                    reloadInFull = true;
                }
            }
        } catch {
            // Offline or refused: what the device holds stays, and the cursor
            // too, so the next check asks for everything since then.
        } finally {
            catalogueBusyRef.current = false;
        }

        if (reloadInFull) {
            await refreshCatalogue();
            return cursorRef.current === null ? null : { full: true };
        }

        return result;
    };

    /** The server is serving a different till bundle from the one running here. */
    const noteBuild = (serverBuild) => {
        if (isNewerBuild(serverBuild)) setUpdateReady(true);
    };

    useEffect(() => {
        sync();
        refreshCatalogue();
        refreshCustomers(vendorId);

        timerRef.current = setInterval(sync, 30_000);
        // Far less often than the sale queue, and only what changed: the
        // whole catalogue is downloaded once, above. The search box already
        // asks the server on every search, and the refresh button runs this
        // on demand, so the timer is about the offline copy staying current.
        catalogueTimerRef.current = setInterval(checkCatalogue, CATALOGUE_CHECK_MS);

        const onOnline = () => { sync(); checkCatalogue(); };
        window.addEventListener('online', onOnline);

        return () => {
            clearInterval(timerRef.current);
            clearInterval(catalogueTimerRef.current);
            window.removeEventListener('online', onOnline);
        };
    }, [vendorId]); // eslint-disable-line react-hooks/exhaustive-deps

    return { syncNow: sync, refreshStuck: reportStuck, refreshCatalogue, checkCatalogue, catalogueLoading, updateReady };
}
