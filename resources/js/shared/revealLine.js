/**
 * Keeps the line a cashier just added in sight.
 *
 * A sale or a delivery grows downwards, and once it is longer than the box
 * the newest line lands below the fold: the till highlighted it, but nobody
 * could see the highlight without scrolling. This brings the line into view
 * inside whichever box scrolls it — and only that box. The browser's own
 * scrollIntoView() also scrolls every overflow-hidden parent, which on the
 * till is the whole screen.
 *
 * Bars pinned inside the box (a sticky table heading, the purchases scan bar
 * and total bar on a phone) are marked `data-pin="top"` or `data-pin="bottom"`
 * and are kept clear of, so the line does not end up hidden behind one.
 *
 * Nothing moves when the line is already fully in view.
 */
export function revealLine(el, { smooth = true } = {}) {
    const box = scrollParent(el);

    if (!box) return 0;

    const delta = scrollNeeded(box.getBoundingClientRect(), el.getBoundingClientRect(), pinInsets(box));

    if (delta === 0) return 0;

    const behavior = smooth && !prefersReducedMotion() ? 'smooth' : 'auto';

    if (typeof box.scrollBy === 'function') {
        box.scrollBy({ top: delta, behavior });
    } else {
        box.scrollTop += delta;
    }

    return delta;
}

/**
 * How far the box must scroll (negative is up) for the line to sit between
 * the pinned bars. A line taller than the room left keeps its top in view —
 * the product name is what the cashier is looking for.
 */
export function scrollNeeded(boxRect, lineRect, { top = 0, bottom = 0 } = {}) {
    const viewTop = boxRect.top + top;
    const viewBottom = boxRect.bottom - bottom;

    if (lineRect.top < viewTop) return Math.round(lineRect.top - viewTop);

    if (lineRect.bottom > viewBottom) {
        return Math.round(Math.min(lineRect.bottom - viewBottom, lineRect.top - viewTop));
    }

    return 0;
}

/**
 * The line flashes for a moment so the eye finds it — on top of any
 * selected-line colour, fading back to it. Colour only, so it is kept for
 * people who ask for less motion.
 */
export function flashLine(el, colour = 'rgba(6, 139, 3, 0.28)', duration = 900) {
    // Not every browser (or the test DOM) has the Web Animations API; the
    // line is still revealed and selected without it.
    el?.animate?.([{ backgroundColor: colour }], { duration, easing: 'ease-out' });
}

/** The nearest parent that actually scrolls. */
function scrollParent(el) {
    for (let node = el?.parentElement; node; node = node.parentElement) {
        const { overflowY } = getComputedStyle(node);

        if ((overflowY === 'auto' || overflowY === 'scroll') && node.scrollHeight > node.clientHeight) {
            return node;
        }
    }

    return null;
}

/** Height of the pinned bars inside the box; a hidden bar measures 0. */
function pinInsets(box) {
    const insets = { top: 0, bottom: 0 };

    box.querySelectorAll('[data-pin]').forEach((pin) => {
        const side = pin.getAttribute('data-pin');

        if (side === 'top' || side === 'bottom') insets[side] += pin.getBoundingClientRect().height;
    });

    return insets;
}

function prefersReducedMotion() {
    return typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true;
}
