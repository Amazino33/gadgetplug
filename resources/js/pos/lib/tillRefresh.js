/**
 * The till's refresh button: products, held sales and the rest, now, without
 * reloading the page.
 *
 * Everything it refreshes also refreshes on its own timer; the button is for
 * the moment a cashier knows something just changed (a price edited in the
 * panel, a sale held on another till) and should not have to wait for it.
 */

/** Between two presses. Each press is a few small requests; a thumb resting on
 * the button should not turn into a stream of them on a shared server. */
export const REFRESH_COOLDOWN_MS = 15_000;

/** Sent on every press, for parts of the till that refresh themselves (an
 * order alert, say) to listen for. */
export const TILL_REFRESH_EVENT = 'pos:refresh';

/** How long the result stays on screen. */
export const REFRESH_NOTE_MS = 4_000;

/**
 * Milliseconds still to wait before another press counts, 0 when it may run.
 */
export function refreshWait(lastPressedAt, now = Date.now()) {
    if (!lastPressedAt) return 0;
    return Math.max(0, REFRESH_COOLDOWN_MS - (now - lastPressedAt));
}

/**
 * What the cashier is told after a press, from what the catalogue check did:
 * null (could not check), { full: true } (reloaded whole) or the counts.
 */
export function describeRefresh(catalogue) {
    if (!catalogue) return "Couldn't reach the server — the till keeps what it has.";
    if (catalogue.full) return 'Products reloaded.';

    const { changed = 0, removed = 0 } = catalogue;
    if (!changed && !removed) return 'Up to date.';

    const parts = [];
    if (changed) parts.push(`${changed} product${changed === 1 ? '' : 's'} updated`);
    if (removed) parts.push(`${removed} no longer on sale`);
    return `${parts.join(', ')}.`;
}
