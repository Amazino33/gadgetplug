/**
 * "You pressed it, and it is working."
 *
 * The panel answers clicks without reloading the page, so for a second or two
 * after picking a date or a tab on a list like Shop Sales nothing seemed to
 * happen — then the numbers changed on their own. Livewire's only sign was a
 * 2px bar at the very top of the screen. This makes the wait visible where the
 * user is looking:
 *
 *  - the part being refreshed (a table's rows, a dashboard card, a report's
 *    results) fades and three bouncing dots sit over it, and it cannot be
 *    clicked again until it is back;
 *  - the button pressed shows the dots too, when Filament has not already
 *    given it a spinner of its own;
 *  - moving to another page fades the page area the same way.
 *
 * Only for what a person did. Background refreshes (notification polling,
 * live tables) never flash a loader: a request counts when it starts within
 * moments of a tap or a key, or follows straight on from one that did.
 *
 * Nothing appears for a load quicker than SHOW_AFTER, so fast pages don't
 * flicker; once shown it stays MIN_SHOWN so it never blinks.
 */
import '../css/panel-loading.css';

export const SHOW_AFTER = 200;
export const MIN_SHOWN = 300;
export const USER_WINDOW = 1500;
// A full page load that turns out to be a download never unloads the page.
const FULL_LOAD_GIVE_UP = 8000;

const WIDGET_ROOTS = '.fi-wi-widget, .fi-wi-stats-overview, .fi-wi-chart';
const TABLE_BODY = '.fi-ta-content-ctn, .fi-ta-empty-state';
const NO_BUTTON_DOTS = '.fi-tabs, .fi-pagination, .fi-ta-header-cell, .fi-dropdown-list';

/** The nearest Livewire component an element belongs to. */
const ownerOf = (el) => el?.closest?.('[wire\\:id]') ?? null;

/** Elements matching `selector` inside `root` that belong to it, not to a component nested in it. */
function owned(root, selector) {
    return [...root.querySelectorAll(selector)].filter((el) => ownerOf(el) === root);
}

/**
 * What to fade while a component reloads: a part marked for it, a table's
 * rows (its search box and filters stay usable), a dashboard card, or the
 * body of a custom page. Nothing for anything else.
 */
export function loadingTargetFor(root) {
    if (!root) return null;

    return owned(root, '[data-loading-area]')[0]
        ?? owned(root, TABLE_BODY)[0]
        ?? (root.matches(WIDGET_ROOTS) ? root : null)
        ?? owned(root, '.fi-page-content')[0]
        ?? null;
}

/**
 * What to fade inside `target` without covering the control the person just
 * used. A report page is its filter form above its figures: changing the
 * period fades the figures and leaves the form usable, rather than fading
 * nothing because the dropdown sits inside the page. Steps down through the
 * one block holding the control until there are other blocks beside it;
 * nothing at all when the control is all there is (someone typing in a box
 * inside the rows).
 */
export function partsToFade(target, controls = []) {
    const inside = controls.filter((c) => c && c !== target && target.contains(c));

    if (inside.length === 0) return [target];

    for (let node = target; ;) {
        const kids = [...node.children];
        const holders = kids.filter((k) => inside.some((c) => k.contains(c)));
        const others = kids.filter((k) => !holders.includes(k));

        if (others.length) return others;
        if (holders.length !== 1) return [];

        node = holders[0];
    }
}

/** A link the browser itself will load as a new page (not one Livewire handles). */
export function isFullPageLink(e, a, loc) {
    if (!a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return false;
    if (a.hasAttribute('download') || (a.target && a.target !== '_self')) return false;

    const href = a.getAttribute('href');

    if (!href || href.startsWith('#') || href.startsWith('javascript:') || href.startsWith('mailto:') || href.startsWith('tel:')) return false;

    let url;
    try { url = new URL(href, loc.href); } catch { return false; }

    if (url.origin !== loc.origin) return false;
    // Same page, other anchor.
    if (url.pathname === loc.pathname && url.search === loc.search && url.hash) return false;
    // A file: it downloads and the page stays.
    if (/\.[a-z0-9]{2,5}$/i.test(url.pathname) && !/\.(html?|php)$/i.test(url.pathname)) return false;

    return true;
}

export function installPanelLoading({ doc = document, win = window, livewire = null, now = () => Date.now() } = {}) {
    let lastUserAt = -Infinity;
    let lastUserEl = null;
    let lastPressed = null;
    let lastPressedAt = -Infinity;

    // key → { parts, overlay, count, timer, shownAt, giveUp }
    const busy = new Map();
    let frame = null;

    // ── What the person did ────────────────────────────────────────────────
    const noteUser = (e) => {
        lastUserAt = now();
        lastUserEl = e.target instanceof win.Element ? e.target : null;
    };

    ['pointerdown', 'keydown', 'input', 'change'].forEach((type) => doc.addEventListener(type, noteUser, true));

    doc.addEventListener('click', (e) => {
        const btn = e.target?.closest?.('button, a.fi-btn, [role=button]');

        if (btn && !btn.closest(NO_BUTTON_DOTS)) {
            lastPressed = btn;
            lastPressedAt = now();
        }
    }, true);

    const recentlyUser = () => now() - lastUserAt <= USER_WINDOW;

    // ── The overlay ────────────────────────────────────────────────────────
    function makeOverlay() {
        const el = doc.createElement('div');
        el.className = 'bz-loading';
        el.setAttribute('role', 'status');
        el.setAttribute('aria-live', 'polite');
        el.innerHTML = '<div class="bz-loading__pill"><span class="bz-loading__dots" aria-hidden="true"><i></i><i></i><i></i></span><span class="bz-loading__label">Loading…</span></div>';
        doc.body.appendChild(el);

        return el;
    }

    /** Over the faded parts, as far as they are on screen and below the top bar. */
    function place(entry) {
        const { parts, overlay } = entry;

        if (!overlay) return;

        const rects = parts.filter((p) => p.isConnected).map((p) => p.getBoundingClientRect()).filter((b) => b.width > 0 && b.height > 0);

        if (rects.length === 0) { overlay.style.display = 'none'; return; }

        const r = {
            top: Math.min(...rects.map((b) => b.top)),
            bottom: Math.max(...rects.map((b) => b.bottom)),
            left: Math.min(...rects.map((b) => b.left)),
            right: Math.max(...rects.map((b) => b.right)),
        };
        const bar = doc.querySelector('.fi-topbar')?.getBoundingClientRect();
        const top = Math.max(r.top, bar ? bar.bottom : 0, 0);
        const bottom = Math.min(r.bottom, win.innerHeight);
        const left = Math.max(r.left, 0);
        const right = Math.min(r.right, win.innerWidth);

        if (bottom - top < 8 || right - left < 8) { overlay.style.display = 'none'; return; }

        Object.assign(overlay.style, {
            display: '',
            top: `${top}px`,
            left: `${left}px`,
            width: `${right - left}px`,
            height: `${bottom - top}px`,
        });
        // Centred in a short area; near the top of a tall one, where the eye is.
        overlay.style.setProperty('--bz-pad', `${Math.max(8, Math.min((bottom - top) / 2 - 22, 140))}px`);
    }

    function follow() {
        if (frame) return;
        frame = win.requestAnimationFrame(() => {
            frame = null;
            busy.forEach(place);
        });
    }

    win.addEventListener('scroll', follow, { capture: true, passive: true });
    win.addEventListener('resize', follow, { passive: true });

    function show(entry) {
        entry.timer = null;
        entry.shownAt = now();
        entry.parts.forEach((p) => p.setAttribute('data-bz-loading', ''));
        entry.overlay = makeOverlay();
        place(entry);
    }

    /** Fade `parts` (one element or several) under the dots, after SHOW_AFTER. */
    function begin(key, parts, { giveUpAfter = null } = {}) {
        let entry = busy.get(key);

        if (entry) {
            entry.count += 1;
            return;
        }

        entry = { parts: [].concat(parts), overlay: null, count: 1, timer: null, shownAt: null, giveUp: null };
        busy.set(key, entry);
        entry.timer = setTimeout(() => show(entry), SHOW_AFTER);

        if (giveUpAfter) entry.giveUp = setTimeout(() => end(key, { all: true }), giveUpAfter);
    }

    function end(key, { all = false } = {}) {
        const entry = busy.get(key);

        if (!entry) return;

        entry.count = all ? 0 : entry.count - 1;

        if (entry.count > 0) return;

        busy.delete(key);
        clearTimeout(entry.timer);
        clearTimeout(entry.giveUp);

        const finish = () => {
            entry.overlay?.remove();
            entry.parts.forEach((p) => p.removeAttribute?.('data-bz-loading'));
        };

        if (entry.shownAt === null) { finish(); return; }

        const left = MIN_SHOWN - (now() - entry.shownAt);

        if (left > 0) setTimeout(finish, left); else finish();
    }

    // The pressed button: dots in place of its label.
    const pressed = new Map(); // button → { count, timer }

    function filamentHasSpinner(btn) {
        return [btn, ...btn.querySelectorAll('*')].some((el) => [...el.attributes].some((a) => a.name.startsWith('wire:loading') && a.name !== 'wire:loading.attr'));
    }

    function pressBegin(btn) {
        const p = pressed.get(btn);

        if (p) { p.count += 1; return; }

        pressed.set(btn, {
            count: 1,
            timer: setTimeout(() => btn.setAttribute('data-bz-pressed', ''), SHOW_AFTER),
        });
    }

    function pressEnd(btn) {
        const p = pressed.get(btn);

        if (!p || --p.count > 0) return;

        pressed.delete(btn);
        clearTimeout(p.timer);
        btn.removeAttribute('data-bz-pressed');
    }

    // ── Livewire requests ──────────────────────────────────────────────────
    function watch(lw) {
        lw.interceptMessage(({ message, onFinish, onSkipped }) => {
            if (!recentlyUser()) return;

            const root = message.component?.el;
            // Typing in a modal's form, or pressing its button: the modal says
            // so itself, and the page behind it is not what is changing.
            const inModal = !!lastUserEl?.closest?.('.fi-modal-window');
            const target = inModal ? null : loadingTargetFor(root);
            // Never over what was just used — the dropdown just changed, the
            // box being typed in — so it stays usable while the rest reloads.
            const parts = target ? partsToFade(target, [lastUserEl, doc.activeElement]) : [];
            const fading = parts.length > 0;

            if (fading) begin(target, parts);

            const btn = now() - lastPressedAt <= USER_WINDOW && lastPressed?.isConnected && !filamentHasSpinner(lastPressed) ? lastPressed : null;

            if (btn) pressBegin(btn);

            let done = false;
            const finish = () => {
                if (done) return;
                done = true;
                // A reply that sets off more (cards reloading after a filter)
                // is still the same press.
                lastUserAt = now();
                if (fading) end(target);
                if (btn) pressEnd(btn);
            };

            // Cancelled and failed messages finish too; a skipped one only
            // says it was skipped.
            onFinish(finish);
            onSkipped?.(finish);
        });
    }

    if (livewire?.interceptMessage) watch(livewire);
    else doc.addEventListener('livewire:init', () => win.Livewire?.interceptMessage && watch(win.Livewire), { once: true });

    // ── Moving between pages ───────────────────────────────────────────────
    const pageArea = () => doc.querySelector('.fi-main-ctn') ?? doc.querySelector('.fi-main') ?? doc.body;

    doc.addEventListener('livewire:navigate', (e) => {
        if (e.defaultPrevented) return;
        end('page', { all: true });
        begin('page', pageArea(), { giveUpAfter: 20000 });
    });
    doc.addEventListener('livewire:navigated', () => end('page', { all: true }));

    // Pages Livewire does not handle (the till, purchases …) load the old way.
    doc.addEventListener('click', (e) => {
        if (isFullPageLink(e, e.target?.closest?.('a[href]'), win.location)) {
            begin('page', pageArea(), { giveUpAfter: FULL_LOAD_GIVE_UP });
        }
    });
    doc.addEventListener('submit', (e) => {
        if (e.defaultPrevented || e.target?.target === '_blank') return;
        begin('page', pageArea(), { giveUpAfter: FULL_LOAD_GIVE_UP });
    });
    // Back from the browser's cache: nothing is loading.
    win.addEventListener('pageshow', () => end('page', { all: true }));

    return { begin, end, busy };
}

if (typeof window !== 'undefined' && !window.__bzPanelLoading && !import.meta.env?.VITEST) {
    window.__bzPanelLoading = installPanelLoading({ livewire: window.Livewire ?? null });
}
