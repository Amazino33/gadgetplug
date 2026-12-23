/**
 * What this bundle is, so a till can be asked what it is actually running.
 *
 * A deploy has three places to fail and they look identical from the counter:
 * the server may not have pulled, it may have pulled without rebuilding, or
 * the device may still be holding an older bundle. Reading a commit off the
 * screen settles which — without it, "is the fix live?" can only be answered
 * by describing symptoms, and symptoms are exactly what is in dispute.
 *
 * The guards matter: these are compile-time substitutions (vite.config.js
 * `define`), so anything importing this outside a Vite build — a bare node
 * script, a test runner configured differently — would otherwise throw on an
 * undefined global rather than simply not knowing its build.
 */
export const BUILD_ID = typeof __BUILD_ID__ !== 'undefined' ? __BUILD_ID__ : 'dev';
export const BUILT_AT = typeof __BUILT_AT__ !== 'undefined' ? __BUILT_AT__ : '';

/** Short enough for a corner of the till, precise enough to act on. */
export const buildLabel = () => (BUILT_AT ? `${BUILD_ID} · ${BUILT_AT}` : BUILD_ID);

/** The file this till's bundle was loaded from, e.g. main-DQ1bMkO9.js. */
let runningEntry = null;

const fileName = (url) => {
    if (typeof url !== 'string' || url === '') return null;

    try {
        return new URL(url, 'http://till.invalid').pathname.split('/').pop() || null;
    } catch {
        return null;
    }
};

/** Called once by the entry (main.jsx) with its own import.meta.url. */
export function setRunningEntry(url) {
    runningEntry = fileName(url);
}

/**
 * Whether the server is serving a different till bundle from this one.
 *
 * Bundles are named by their content, so a different name is a different
 * build; the server only ever serves the latest, so different means newer.
 * Unknown on either side is never "newer" — a till must not nag to reload
 * on a guess.
 */
export function isNewerBuild(serverBuild) {
    return Boolean(serverBuild && runningEntry && serverBuild !== runningEntry);
}

/** The till bundle the server serves now, read off this page as the server sends it. */
export async function serverTillEntry() {
    const r = await fetch(window.location.href, { cache: 'no-store', credentials: 'same-origin', headers: { Accept: 'text/html' } });
    if (!r.ok) return null;
    const m = (await r.text()).match(/\/build\/assets\/(main-[A-Za-z0-9_-]+\.js)/);
    return m ? m[1] : null;
}

const RELOADED_FOR = 'pos_reloaded_for';

/**
 * On the sign-in screen (nobody signed in, so no sale to disturb): load the
 * newer till if the server has one. Online only, and once per new bundle, so
 * a page still serving the old file can never make the till reload in a loop.
 * Returns whether it reloaded.
 */
export async function reloadIfNewerTill(reload = () => window.location.reload()) {
    if (typeof navigator !== 'undefined' && navigator.onLine === false) return false;
    try {
        const entry = await serverTillEntry();
        if (!isNewerBuild(entry)) return false;
        if (sessionStorage.getItem(RELOADED_FOR) === entry) return false;
        sessionStorage.setItem(RELOADED_FOR, entry);
        reload();
        return true;
    } catch {
        return false;
    }
}
