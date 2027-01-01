import { db } from './db';
import { serverNow } from './clock';
import { cartLinesFromSale } from './recoverSale';
import { isRefused, isReturned } from './syncQueue';
import { messageOf } from './stuckSales';

// How long a till keeps its own sales. Seven days is a working week: long
// enough to answer "what did I sell on Monday" and reprint for a customer who
// comes back, short enough that a busy counter on a cheap Android device does
// not grow without bound.
export const RETENTION_DAYS = 7;

const cutoff = () => Date.now() - RETENTION_DAYS * 24 * 60 * 60 * 1000;

const toMillis = (value) => {
    const ms = new Date(value ?? 0).getTime();

    return Number.isNaN(ms) ? 0 : ms;
};

/**
 * Record a completed sale on the device.
 *
 * Called for EVERY sale, not only the ones that failed to reach the server.
 * The queue in offlineSales exists to get a sale uploaded; this exists so the
 * cashier can still see it afterwards, which is a different job.
 */
export async function recordSale(sale, cashierId) {
    if (!cashierId) return null;

    // A sale that went straight up already carries its server identity; one
    // that was queued has only its offline_id until sync fills the rest in.
    const row = {
        cashier_id:      cashierId,
        // Whose shop: a cashier can work for two on the one device.
        vendor_id:       sale.vendor_id ?? null,
        server_id:       sale.id ?? null,
        reference:       sale.reference ?? null,
        offline_id:      sale.offline_id ?? null,
        // The address the printed QR opens. Kept so a reprint draws the very
        // same code as the original.
        public_token:    sale.public_token ?? null,
        completed_at:    sale.completed_at ?? serverNow().toISOString(),
        total:           sale.total ?? 0,
        subtotal:        sale.subtotal ?? null,
        discount_amount: sale.discount_amount ?? 0,
        vat_amount:      sale.vat_amount ?? 0,
        payment_method:  sale.payment_method ?? null,
        items:           sale.items ?? [],

        // Everything below exists so a reprint from this device is the same
        // receipt the customer got the first time.
        //
        // These were not kept before, which did not show while the offline
        // print was the screen modal — it had no tender or change line to
        // leave blank. Now that the till builds the real 80mm document, a
        // reprint with no connection would have come out missing exactly the
        // figures a customer comes back to argue about.
        amount_tendered: sale.amount_tendered ?? null,
        change_given:    sale.change_given ?? null,
        payments:        sale.payments ?? null,
        bank_transfer_reference: sale.bank_transfer_reference ?? null,
        // Name and phone only, matching what the customer cache keeps: a
        // receipt names its customer, and a stale balance is worse than none.
        customer:        sale.customer
            ? { name: sale.customer.name ?? null, phone: sale.customer.phone ?? null }
            : null,
        // The rate this sale was computed with, so a reprint cannot invent one.
        vat_rate:        sale.vat_rate ?? null,
        vat_enabled:     sale.vat_enabled ?? null,
        cashier_name:    sale.cashier_name ?? null,
        // Local rows are always "completed": a void or a refund happens on the
        // server, and the device cannot know about one it never saw. The server
        // copy overrides this whenever the till is online, which is why status
        // must never be trusted from here alone.
        status:          'completed',
        synced:          sale.id ? 1 : 0,
    };

    return db.sales.add(row);
}

/**
 * Fill in a queued sale's server identity once it has uploaded.
 *
 * Without this a synced sale keeps only its offline_id, so its receipt can
 * never be fetched and it would appear twice the moment the server copy
 * arrived alongside it.
 */
export async function markSaleSynced(offlineId, { id, reference, public_token } = {}) {
    if (!offlineId) return 0;

    return db.sales
        .where('offline_id')
        .equals(offlineId)
        .modify((row) => {
            row.server_id = id ?? null;
            row.reference = reference ?? null;
            row.synced    = 1;

            // The token the till minted is what is on the customer's paper, so
            // it is never replaced; the server's is only taken by a row that
            // somehow has none.
            row.public_token ??= public_token ?? null;
        });
}

/**
 * Forgets a sale the device recorded but the server never accepted.
 *
 * Used when a rejected sale is pulled back into the cart to be rung again:
 * without this the till would keep showing the refused attempt in its history
 * beside the corrected one, as though the goods had gone out twice.
 *
 * Deliberately narrow — it only ever matches a local, unsynced row. A sale
 * carrying a server id is a real sale and is not the device's to erase.
 */
export async function forgetUnsyncedSale(offlineId) {
    if (!offlineId) return 0;

    return db.sales
        .where('offline_id')
        .equals(offlineId)
        .filter((sale) => ! sale.server_id)
        .delete();
}

/** The refusal reason for each refused sale in the queue, by offline id. */
export async function refusedSales() {
    const queue = await db.offlineSales.where('synced').equals(0).toArray();

    return new Map(queue.filter(isRefused).map((row) => [row.offline_id, isReturned(row)
        ? 'Back in the cart, waiting to be rung again.'
        : messageOf(row)]));
}

/**
 * Hands a refused sale's lines back for the cart, to be corrected and rung again.
 *
 * Safe only because the server refused it: its transaction rolled back, so no
 * stock moved and no money was posted, and the only trace is on this device.
 * It stays there, marked, until its replacement is saved (settleReturnedSale):
 * it used to be deleted here, so clearing the cart lost the sale for good. A
 * sale merely waiting to upload is never taken
 * back: it may be in flight, and ringing it again would record it twice.
 *
 * Lines are rebuilt from today's catalogue rather than from the sale's own —
 * see lib/recoverSale for why the bare lines could not be repriced.
 *
 * @returns {Promise<{lines: array, completedAt: string|null, customer: object|null, offlineId: string}|null>} null if
 *          there is nothing refused to take back
 */
export async function takeBackRefusedSale(offlineId) {
    if (!offlineId) return null;

    const row = await db.offlineSales.where('offline_id').equals(offlineId).first();

    if (!isRefused(row) || isReturned(row)) return null;

    const items = row.items ?? [];
    const catalogue = await db.products.bulkGet(items.map((i) => i.product_id));

    await db.offlineSales.update(row.id, { sync_status: 'returned', returned_from: row.sync_status });

    // The day the goods actually left, carried back so the corrected sale is
    // recorded then rather than on the day it was put right. And who bought
    // them: a corrected credit sale must still be owed by the same person.
    return {
        offlineId: row.offline_id,
        lines: cartLinesFromSale(items, catalogue),
        completedAt: row.completed_at ?? null,
        customer: row.customer?.name
            ? { ...row.customer, id: row.customer_id ?? null, vendor_id: row.vendor_id ?? null }
            : null,
    };
}

/** The corrected sale is saved: the refused one it replaces goes. In the same transaction. */
export async function settleReturnedSale(offlineId) {
    if (!offlineId) return;

    const gone = await db.offlineSales.where('offline_id').equals(offlineId).filter(isReturned).delete();

    if (gone > 0) await forgetUnsyncedSale(offlineId);
}

/** The cart was cleared instead: the sale goes back on the stuck list. Resolves to whether it did. */
export async function putBackReturnedSale(offlineId) {
    if (!offlineId) return false;

    return await restore((row) => row.offline_id === offlineId) > 0;
}

/**
 * Puts back every returned sale that is not the one in the cart.
 *
 * Signing out empties the cart, and a till can be switched off half-way.
 */
export function putBackOrphanedReturns(inCart) {
    return restore((row) => row.offline_id !== inCart);
}

const restore = (which) => db.offlineSales.where('synced').equals(0)
    .filter((row) => isReturned(row) && which(row))
    .modify((row) => {
        row.sync_status = row.returned_from ?? 'rejected';
        delete row.returned_from;
    });

/** This cashier's sales in this shop held on the device, newest first. */
export async function localSales(cashierId, vendorId) {
    if (!cashierId) return [];

    const rows = (await db.sales.where('cashier_id').equals(cashierId).toArray())
        .filter((row) => !row.trimmed && (row.vendor_id == null || Number(row.vendor_id) === Number(vendorId)));

    return rows.sort((a, b) => toMillis(b.completed_at) - toMillis(a.completed_at));
}

/**
 * Merge what the device knows with what the server says.
 *
 * The server wins on anything it has an opinion about: a sale voided or
 * refunded after the fact is still "completed" locally, and showing that to a
 * cashier would be worse than showing nothing. Local rows survive only when the
 * server has no copy — either the sale has not synced yet, or it is older than
 * the page the server returned.
 */
export function mergeSales(local, server) {
    const merged = [...server];
    const seen = new Set();

    for (const sale of server) {
        if (sale.id) seen.add(`id:${sale.id}`);
        if (sale.reference) seen.add(`ref:${sale.reference}`);
    }

    for (const sale of local) {
        const byId = sale.server_id ? seen.has(`id:${sale.server_id}`) : false;
        const byRef = sale.reference ? seen.has(`ref:${sale.reference}`) : false;

        if (byId || byRef) continue;

        merged.push({
            id:              sale.server_id,
            reference:       sale.reference,
            completed_at:    sale.completed_at,
            total:           sale.total,
            payment_method:  sale.payment_method,
            items:           sale.items,
            status:          sale.status,
            offline_id:      sale.offline_id ?? null,
            // Everything a reprint prints. Without these a reprint of a sale
            // that has not synced came out with no tender, no change, no
            // customer and no QR, though the device had kept all of it.
            public_token:    sale.public_token ?? null,
            subtotal:        sale.subtotal,
            discount_amount: sale.discount_amount,
            vat_amount:      sale.vat_amount,
            vat_rate:        sale.vat_rate,
            vat_enabled:     sale.vat_enabled,
            amount_tendered: sale.amount_tendered,
            change_given:    sale.change_given,
            payments:        sale.payments,
            bank_transfer_reference: sale.bank_transfer_reference,
            customer:        sale.customer,
            cashier_name:    sale.cashier_name,
            // Lets the screen say so, rather than presenting an unsynced sale
            // as though the server had confirmed it.
            pending_sync:    sale.synced !== 1,
        });
    }

    return merged.sort((a, b) => toMillis(b.completed_at) - toMillis(a.completed_at));
}

/**
 * Record money handed back out of this drawer.
 *
 * The till kept no local record of a refund at all: ReturnModal posted to the
 * server and wrote nothing here. That did not show while the device only ever
 * listed what it sold, but a cash-up counts the drawer — and a refund the
 * device does not know about is money it still believes is in there. The
 * cashier would have been told they were short by exactly what they handed
 * back, on the one day they could least afford a false accusation.
 *
 * Attributed to whoever processed the refund, not whoever made the sale: it is
 * their drawer the notes came out of. Same rule the server applies.
 */
export async function recordRefund(refund, cashierId) {
    if (!cashierId) return null;

    const amount = Number(refund?.refund_amount ?? 0);

    if (!Number.isFinite(amount) || amount <= 0) return null;

    return db.refunds.add({
        cashier_id:     cashierId,
        server_id:      refund.id ?? null,
        reference:      refund.reference ?? null,
        original_sale:  refund.original_sale_id ?? null,
        refund_amount:  amount,
        // cash | card | bank_transfer | store_credit. Store credit moves no
        // money at all, so the drawer figure has to be able to tell them apart.
        refund_method:  refund.refund_method ?? null,
        created_at:     refund.created_at ?? serverNow().toISOString(),
    });
}

/** Refunds this cashier paid out, held on the device. */
export async function localRefunds(cashierId) {
    if (!cashierId) return [];

    const rows = await db.refunds.where('cashier_id').equals(cashierId).toArray();

    return rows.sort((a, b) => toMillis(b.created_at) - toMillis(a.created_at));
}

/**
 * Drop anything past the retention window.
 *
 * Deliberately not scoped to one cashier: a device shared by staff who have
 * since left would otherwise keep their rows for ever, since nothing would
 * ever run a prune under their id.
 */
export async function pruneOldSales() {
    const rows = await db.sales.toArray();
    const stale = rows.filter((row) => toMillis(row.completed_at) < cutoff()).map((row) => row.id);

    const refunds = await db.refunds.toArray();
    const staleRefunds = refunds
        .filter((row) => toMillis(row.created_at) < cutoff())
        .map((row) => row.id);

    if (staleRefunds.length > 0) await db.refunds.bulkDelete(staleRefunds);
    if (stale.length === 0) return staleRefunds.length;

    await db.sales.bulkDelete(stale);

    return stale.length + staleRefunds.length;
}

/**
 * Takes what was sold, and to whom, off the device: at sign-out, and when the
 * till is signed in to a different shop.
 *
 * Only sales the server has. One still waiting to upload exists nowhere else.
 *
 * The amounts stay, with nothing a person could be known by. The cash-up count
 * is worked out from these rows, and a cashier who signed out at lunch would
 * otherwise come back to a till that thinks the morning never happened. They
 * are never listed (localSales), and go after seven days like any other.
 */
export async function clearUploadedSales() {
    const keep = ['id', 'cashier_id', 'vendor_id', 'completed_at', 'total', 'payment_method',
        'amount_tendered', 'change_given', 'status', 'channel', 'synced', 'offline_id'];

    await db.transaction('rw', db.sales, db.offlineSales, async () => {
        const done = (await db.sales.toArray()).filter((row) => row.synced === 1 && !row.trimmed);

        await db.sales.bulkPut(done.map((row) => ({
            ...Object.fromEntries(keep.filter((k) => k in row).map((k) => [k, row[k]])),
            payments: row.payments?.map?.(({ method, amount }) => ({ method, amount })) ?? null,
            trimmed: 1,
        })));

        await db.offlineSales.where('synced').equals(1).delete();
    });
}

/**
 * Keep the rendered receipt on the device.
 *
 * The receipt is a server-rendered document — it carries the QR, the store
 * address and the vendor's own settings, none of which the till can rebuild
 * from a cart. Storing the HTML the first time it is fetched is what lets a
 * cashier hand a customer the same receipt later with no connection. It is a
 * few kilobytes per sale, inside a seven-day window, so it prunes itself along
 * with the sale it belongs to.
 */
export async function cacheReceipt(serverId, html) {
    if (!serverId || !html) return 0;

    return db.sales.where('server_id').equals(serverId).modify({ receipt_html: html });
}

/** The stored receipt for a sale, or null if this device never fetched one. */
export async function cachedReceipt(serverId) {
    if (!serverId) return null;

    const row = await db.sales.where('server_id').equals(serverId).first();

    return row?.receipt_html ?? null;
}
