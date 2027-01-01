/**
 * The server's clock, as this till last measured it, and the shop's timezone.
 *
 * A till stamps its own sales because most of them are queued and sent later.
 * A shop PC with the wrong time or timezone would stamp them wrong, and the
 * sale would be filed under the wrong day. Every POS response carries the
 * server's time; the gap between that and this device's clock is kept here and
 * added to every time the till records, so a wrong PC clock is corrected even
 * while the till is offline.
 *
 * Kept in localStorage rather than memory so a till reopened without a signal
 * still corrects by the last gap it knew.
 */

/** The shop's clock. Everything shown to a person is formatted in it. */
export const TIMEZONE = 'Africa/Lagos';

const OFFSET_KEY = 'pos_clock_offset_ms';

/** Milliseconds to add to this device's clock to read the server's. */
export function clockOffset() {
    try {
        const value = Number(localStorage.getItem(OFFSET_KEY));

        return Number.isFinite(value) ? value : 0;
    } catch {
        return 0;
    }
}

/**
 * Learn the gap from a server reply.
 *
 * The server stamped its time somewhere between the request leaving and the
 * reply arriving, so it is compared against the midpoint of the two. On a slow
 * link that keeps the error to half the round trip rather than all of it.
 */
export function recordServerTime(serverMs, sentAt, receivedAt = Date.now()) {
    const server = Number(serverMs);

    if (!Number.isFinite(server) || server <= 0) return;

    const sent = Number.isFinite(sentAt) ? sentAt : receivedAt;
    const offset = Math.round(server - (sent + receivedAt) / 2);

    try {
        localStorage.setItem(OFFSET_KEY, String(offset));
    } catch {
        // Storage refused (private mode, full). The till keeps working on its
        // own clock, which is what it did before this existed.
    }
}

/** Now, on the server's clock. Use this for any time that gets saved. */
export function serverNow() {
    return new Date(Date.now() + clockOffset());
}

function toDate(value) {
    // new Date(null) is 1970, not "no time".
    if (value == null || value === '') return null;

    const at = value instanceof Date ? value : new Date(value);

    return Number.isNaN(at.getTime()) ? null : at;
}

/**
 * A stored time formatted on the shop's clock, whatever timezone the PC is set
 * to. Empty for a missing or unreadable value rather than "Invalid Date".
 */
export function formatInShopTime(value, locale, options = {}) {
    const at = toDate(value);

    return at ? at.toLocaleString(locale, { ...options, timeZone: TIMEZONE }) : '';
}

export function formatShopDate(value, locale = 'en-GB', options = {}) {
    const at = toDate(value);

    return at ? at.toLocaleDateString(locale, { ...options, timeZone: TIMEZONE }) : '';
}

export function formatShopTime(value, locale = 'en-NG', options = {}) {
    const at = toDate(value);

    return at ? at.toLocaleTimeString(locale, { ...options, timeZone: TIMEZONE }) : '';
}
