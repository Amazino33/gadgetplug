/** Numbers and times as the shop reads them (Lagos time, naira). */

export function qty(n) {
    const v = Number(n) || 0;
    return v.toLocaleString('en-NG', { maximumFractionDigits: 2 });
}

/** "+5", "−3", or "✓" when it matches. */
export function gap(n) {
    const v = Number(n) || 0;
    if (v === 0) return '✓';
    return (v > 0 ? '+' : '−') + qty(Math.abs(v));
}

/** "₦12,500" with a sign when asked; null stays null. */
export function naira(n, { sign = false, decimals = 0 } = {}) {
    if (n === null || n === undefined) return null;
    const v = Number(n) || 0;
    const body = '₦' + Math.abs(v).toLocaleString('en-NG', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
    if (!sign || v === 0) return v < 0 ? '−' + body : body;
    return (v > 0 ? '+' : '−') + body;
}

/** "₦1.2m", "₦904k": for small chips. */
export function nairaShort(n) {
    const v = Math.abs(Number(n) || 0);
    if (v >= 1e6) return '₦' + (v / 1e6).toFixed(v >= 1e7 ? 0 : 1).replace(/\.0$/, '') + 'm';
    if (v >= 1e3) return '₦' + Math.round(v / 1e3) + 'k';
    return '₦' + Math.round(v);
}

export function when(iso) {
    if (!iso) return null;
    return new Date(iso).toLocaleString('en-NG', {
        weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', timeZone: 'Africa/Lagos',
    });
}

/** "just now", "4 min ago", "1 h 20 min ago"; older than a day: the date. */
export function ago(iso, now = Date.now()) {
    if (!iso) return null;
    const mins = Math.floor((now - new Date(iso).getTime()) / 60000);
    if (mins < 1) return 'just now';
    if (mins < 60) return `${mins} min ago`;
    if (mins < 24 * 60) return `${Math.floor(mins / 60)} h${mins % 60 ? ` ${mins % 60} min` : ''} ago`;
    return when(iso);
}

export function today() {
    return new Date().toLocaleDateString('en-CA', { timeZone: 'Africa/Lagos' });
}

/** Tailwind classes for a gap: red short, green over, grey when it matches. */
export function gapTone(n) {
    const v = Number(n) || 0;
    if (v < 0) return 'text-red-600 dark:text-red-400';
    if (v > 0) return 'text-emerald-600 dark:text-emerald-400';
    return 'text-gray-400';
}
