import { db } from './db';
import { isRefused, isReturned } from './syncQueue';

/**
 * Why sales get stuck, in the order the list shows them, and what puts each
 * right. The codes come from the server (App\Support\Pos\StuckReason); the
 * wording is here because the till has to explain itself with no signal.
 */
export const REASONS = {
    insufficient_stock: {
        title: 'Not enough stock',
        advice: 'The records show less than you sold. Ask a manager to correct the stock for this branch, then tap Retry all.',
    },
    below_floor: {
        title: 'Price too low',
        advice: 'Retry will not fix this. Tap Return to cart, correct the price and take the payment again.',
    },
    branch: {
        title: 'Branch problem',
        advice: 'Do what the red message says, then tap Retry all.',
    },
    other_cashier: {
        title: 'Waiting for another cashier',
        advice: 'It goes up when the cashier who made the sale signs in on this till.',
    },
    server_problem: {
        title: 'Server problem',
        advice: 'Nothing is wrong with the sale. Tap Retry all. If it keeps coming back, tell your manager.',
    },
    refused: {
        title: 'Refused',
        advice: 'Read the red message. Tap Retry all once it is fixed, or Return to cart to correct the sale.',
    },
};

/** The reason for one sale. Sales stuck before the server sent codes are told by their message. */
export function reasonOf(sale) {
    if (REASONS[sale.sync_code]) return sale.sync_code;

    const message = sale.sync_error ?? '';

    if (/^insufficient stock/i.test(message)) return 'insufficient_stock';
    if (/cannot go below|takes this sale below/i.test(message)) return 'below_floor';
    if (/rung by another cashier/i.test(message)) return 'other_cashier';
    if (/more than one branch|assigned to (any|the) branch|not assigned to\. It will sync/i.test(message)) return 'branch';

    return sale.sync_status === 'error' ? 'server_problem' : 'refused';
}

/** The red line under a sale. An old technical message means nothing at a counter. */
export function messageOf(sale) {
    if (reasonOf(sale) === 'server_problem') return 'The server had a problem saving this sale.';

    return sale.sync_error || 'Refused by the server.';
}

/** [{ reason, title, advice, sales, total }], in the order above. */
export function groupStuck(sales) {
    return Object.keys(REASONS)
        .map((reason) => {
            const own = sales.filter((s) => reasonOf(s) === reason);

            return { reason, ...REASONS[reason], sales: own, total: own.reduce((sum, s) => sum + (Number(s.total) || 0), 0) };
        })
        .filter((group) => group.sales.length > 0);
}

/** Whether somebody else rang it. A sale from before that was recorded is nobody else's. */
export const isAnothers = (sale, cashierId) => sale.cashier_id != null && sale.cashier_id !== cashierId;

/**
 * Asks for these to be sent again.
 *
 * Another cashier's sale cannot go up under this login (it would put their
 * takings in this drawer), so it stays on the list, marked to be sent when they
 * sign in. It used to vanish from the list and wait with nothing to say so.
 */
export async function requestRetry(sales, cashierId) {
    await db.transaction('rw', db.offlineSales, async () => {
        for (const sale of sales) {
            const row = await db.offlineSales.get(sale.id);

            // Gone up, or back in the cart, since the list was drawn.
            if (!isRefused(row) || isReturned(row)) continue;

            await db.offlineSales.update(sale.id, isAnothers(row, cashierId)
                ? { retry_requested: 1 }
                : cleared);
        }
    });
}

/** A refused sale as if it had never been tried. */
const cleared = {
    sync_status: undefined, sync_error: undefined, sync_code: undefined,
    retry_requested: undefined, retry_count: undefined, retry_at: undefined,
};

/** The sales somebody else asked to have sent once this cashier signed in. */
export async function takeUpRequestedRetries(cashierId) {
    await db.offlineSales.where('synced').equals(0)
        .filter((row) => row.retry_requested === 1 && isRefused(row) && !isReturned(row) && !isAnothers(row, cashierId))
        .modify((row) => { Object.keys(cleared).forEach((key) => { delete row[key]; }); });
}

/** What became of a retry: { sent, stuck, waiting }. */
export async function retryOutcome(ids) {
    const rows = await db.offlineSales.bulkGet(ids);
    const stuck = rows.filter((row) => isRefused(row)).length;
    const sent = rows.filter((row) => !row || row.synced === 1).length;

    return { sent, stuck, waiting: rows.length - sent - stuck };
}

/**
 * The refused sales in the queue, each with who rang it.
 *
 * The name is on the queue row from now on; for one queued before that it is
 * on the till's own history of the sale.
 */
export async function refusedRows() {
    const rows = (await db.offlineSales.where('synced').equals(0).toArray()).filter(isRefused);
    const nameless = rows.filter((row) => !row.cashier_name).map((row) => row.offline_id);

    if (nameless.length === 0) return rows;

    const names = new Map((await db.sales.where('offline_id').anyOf(nameless).toArray()).map((s) => [s.offline_id, s.cashier_name]));

    return rows.map((row) => (row.cashier_name ? row : { ...row, cashier_name: names.get(row.offline_id) ?? null }));
}
