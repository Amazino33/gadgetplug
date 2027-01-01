/** Refused, then sent back to the cart to be corrected. Kept until its replacement is saved. */
export const isReturned = (row) => row?.synced !== 1 && row?.sync_status === 'returned';

/** Whether the server refused a queued sale, which is what makes it safe to take back. */
export function isRefused(row) {
    return row != null && row.synced !== 1
        && ['rejected', 'error', 'returned'].includes(row.sync_status);
}

/**
 * The queued sales the signed-in cashier may send up.
 *
 * Only their own. The queue lives on the device, not the login, so it can hold
 * sales rung by whoever used this till before — and the server records a synced
 * sale against the login that sent it. Sending someone else's would put their
 * takings in this cashier's drawer; theirs wait until they sign in again.
 *
 * A sale queued before the till recorded who rang it has no cashier_id. Those
 * go up with whoever is signed in, as they always did — there is nobody else
 * to wait for.
 *
 * Sales the server already refused stay out: they need a person, not a retry.
 * One the server merely failed on waits for its turn (see afterServerProblem).
 */
export function salesToSync(unsynced, cashierId, now = Date.now()) {
    return unsynced.filter((sale) =>
        !isRefused(sale)
        && (sale.cashier_id == null || sale.cashier_id === cashierId)
        && !(sale.retry_at > now)
    );
}

/** How long to leave a sale after each server problem before sending it again. */
export const SERVER_RETRY_MS = [30_000, 60_000, 2 * 60_000, 5 * 60_000, 10 * 60_000];

/**
 * What to note on a sale the server could not save.
 *
 * Nothing is wrong with the sale, so it is sent again by itself, further apart
 * each time. After the last try it is put in front of a person, because by then
 * it is not a passing problem.
 */
export function afterServerProblem(sale, result, now = Date.now()) {
    const tried = sale.retry_count ?? 0;

    if (tried < SERVER_RETRY_MS.length) {
        return { retry_count: tried + 1, retry_at: now + SERVER_RETRY_MS[tried] };
    }

    return { sync_status: 'error', sync_code: result.code, sync_error: result.message, retry_count: undefined, retry_at: undefined };
}
