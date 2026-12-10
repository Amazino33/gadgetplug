import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { MIN_SHOWN, SHOW_AFTER, USER_WINDOW, installPanelLoading, isFullPageLink, loadingTargetFor, partsToFade } from './panel-loading';

// ── What fades ───────────────────────────────────────────────────────────────

describe('loadingTargetFor', () => {
    afterEach(() => { document.body.innerHTML = ''; });

    const root = (html, cls = '') => {
        document.body.innerHTML = `<div wire:id="page" class="${cls}">${html}</div>`;
        return document.body.firstElementChild;
    };

    it("fades a table's rows, not its search box and filters", () => {
        const r = root('<div class="fi-page-content"><div class="fi-ta-ctn"><div class="fi-ta-header-toolbar"><input></div><div class="fi-ta-content-ctn" id="rows"></div></div></div>');
        expect(loadingTargetFor(r).id).toBe('rows');
    });

    it('fades the empty state when the filter left no rows', () => {
        const r = root('<div class="fi-page-content"><div class="fi-ta-empty-state" id="empty"></div></div>');
        expect(loadingTargetFor(r).id).toBe('empty');
    });

    it('prefers a part the page marked itself', () => {
        const r = root('<div class="fi-page-content"><div data-loading-area id="mine"></div><div class="fi-ta-content-ctn"></div></div>');
        expect(loadingTargetFor(r).id).toBe('mine');
    });

    it('ignores a table that belongs to a component nested inside', () => {
        const r = root('<div class="fi-page-content" id="page"><div wire:id="inner"><div class="fi-ta-content-ctn"></div></div></div>');
        expect(loadingTargetFor(r).id).toBe('page');
    });

    it('fades a dashboard card as a whole', () => {
        const r = root('<div>numbers</div>', 'fi-wi-stats-overview');
        expect(loadingTargetFor(r)).toBe(r);
    });

    it('has nothing to fade for a component with none of these', () => {
        expect(loadingTargetFor(root('<span>bell</span>'))).toBeNull();
        expect(loadingTargetFor(null)).toBeNull();
    });
});

// ── Links that load a new page the old way ───────────────────────────────────

describe('isFullPageLink', () => {
    const loc = new URL('https://bizac.test/plug/shop/pos-sales');
    const link = (attrs) => {
        const a = document.createElement('a');
        Object.entries(attrs).forEach(([k, v]) => a.setAttribute(k, v));
        return a;
    };
    const click = (over = {}) => ({ defaultPrevented: false, button: 0, metaKey: false, ctrlKey: false, shiftKey: false, altKey: false, ...over });

    it('is true for a plain link to another page here', () => {
        expect(isFullPageLink(click(), link({ href: '/sales-point' }), loc)).toBe(true);
    });

    it('is false for what Livewire, a new tab, a download or an anchor handles', () => {
        expect(isFullPageLink(click({ defaultPrevented: true }), link({ href: '/plug/shop' }), loc)).toBe(false);
        expect(isFullPageLink(click({ ctrlKey: true }), link({ href: '/sales-point' }), loc)).toBe(false);
        expect(isFullPageLink(click(), link({ href: '/sales-point', target: '_blank' }), loc)).toBe(false);
        expect(isFullPageLink(click(), link({ href: '/exports/sales.xlsx' }), loc)).toBe(false);
        expect(isFullPageLink(click(), link({ href: '/x', download: '' }), loc)).toBe(false);
        expect(isFullPageLink(click(), link({ href: '#top' }), loc)).toBe(false);
        expect(isFullPageLink(click(), link({ href: 'https://wa.me/234' }), loc)).toBe(false);
    });
});

// ── Never over the control just used ─────────────────────────────────────────

describe('partsToFade', () => {
    afterEach(() => { document.body.innerHTML = ''; });

    it('fades the whole area when the control is elsewhere', () => {
        document.body.innerHTML = '<button id="b"></button><div id="rows"><p></p></div>';
        const rows = document.getElementById('rows');

        expect(partsToFade(rows, [document.getElementById('b')])).toEqual([rows]);
    });

    it('on a report, fades the figures and leaves the filter form usable', () => {
        // The Sales Report: the period dropdown and the figures share the page body.
        document.body.innerHTML = `
            <div id="page">
                <div id="form"><div><select id="period"></select></div></div>
                <div id="cards"></div>
                <div id="channels"></div>
            </div>`;
        const parts = partsToFade(document.getElementById('page'), [document.getElementById('period')]);

        expect(parts.map((p) => p.id)).toEqual(['cards', 'channels']);
    });

    it('steps down through a wrapper that holds everything', () => {
        document.body.innerHTML = '<div id="page"><div><div id="form"><input id="q"></div><div id="results"></div></div></div>';

        expect(partsToFade(document.getElementById('page'), [document.getElementById('q')]).map((p) => p.id)).toEqual(['results']);
    });

    it('fades nothing when the control is all there is', () => {
        document.body.innerHTML = '<div id="rows"><input id="q"></div>';

        expect(partsToFade(document.getElementById('rows'), [document.getElementById('q')])).toEqual([]);
    });
});

// ── Requests ─────────────────────────────────────────────────────────────────

describe('installPanelLoading', () => {
    let livewire;
    let intercept;

    // One Livewire message on `component`; returns its finish().
    function send(component) {
        const cbs = {};
        intercept({
            message: { component: { el: component } },
            onFinish: (cb) => { cbs.finish = cb; },
            onSkipped: (cb) => { cbs.skipped = cb; },
        });
        return { finish: () => cbs.finish?.(), skip: () => cbs.skipped?.() };
    }

    const overlay = () => document.querySelector('.bz-loading');

    beforeEach(() => {
        vi.useFakeTimers();
        document.body.innerHTML = `
            <main class="fi-main-ctn">
                <div wire:id="page" id="page">
                    <div class="fi-page-content">
                        <div class="fi-ta-ctn">
                            <input id="search">
                            <button id="apply">Apply</button>
                            <button id="action"><span wire:loading.delay.default="">…</span>Void</button>
                            <div class="fi-ta-content-ctn" id="rows"></div>
                        </div>
                    </div>
                </div>
            </main>`;
        livewire = { interceptMessage: (cb) => { intercept = cb; } };
        installPanelLoading({ livewire });
    });

    afterEach(() => {
        vi.useRealTimers();
        document.body.innerHTML = '';
    });

    const page = () => document.getElementById('page');
    const rows = () => document.getElementById('rows');
    const tap = (el) => {
        el.dispatchEvent(new Event('pointerdown', { bubbles: true }));
        el.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    };

    it('fades the rows under the dots after a tap, and clears them when the answer is in', () => {
        tap(document.getElementById('apply'));
        const msg = send(page());

        vi.advanceTimersByTime(SHOW_AFTER);
        expect(rows().hasAttribute('data-bz-loading')).toBe(true);
        expect(overlay()).not.toBeNull();
        expect(overlay().textContent).toContain('Loading');

        msg.finish();
        vi.advanceTimersByTime(MIN_SHOWN);
        expect(rows().hasAttribute('data-bz-loading')).toBe(false);
        expect(overlay()).toBeNull();
    });

    it('shows nothing at all for an answer quicker than the delay', () => {
        tap(document.getElementById('apply'));
        const msg = send(page());

        vi.advanceTimersByTime(SHOW_AFTER - 50);
        msg.finish();
        vi.advanceTimersByTime(1000);

        expect(overlay()).toBeNull();
        expect(rows().hasAttribute('data-bz-loading')).toBe(false);
    });

    it('stays quiet for background refreshes nobody asked for', () => {
        vi.advanceTimersByTime(USER_WINDOW + 1);
        send(page());
        vi.advanceTimersByTime(SHOW_AFTER * 3);

        expect(overlay()).toBeNull();
    });

    it('clears a skipped request too, so the dots never stick', () => {
        tap(document.getElementById('apply'));
        const msg = send(page());
        vi.advanceTimersByTime(SHOW_AFTER);

        msg.skip();
        vi.advanceTimersByTime(MIN_SHOWN);
        expect(overlay()).toBeNull();
    });

    it('puts the dots on a plain button pressed, but leaves Filament spinners alone', () => {
        const apply = document.getElementById('apply');
        tap(apply);
        const a = send(page());
        vi.advanceTimersByTime(SHOW_AFTER);
        expect(apply.hasAttribute('data-bz-pressed')).toBe(true);
        a.finish();
        expect(apply.hasAttribute('data-bz-pressed')).toBe(false);

        const action = document.getElementById('action');
        tap(action);
        send(page());
        vi.advanceTimersByTime(SHOW_AFTER);
        expect(action.hasAttribute('data-bz-pressed')).toBe(false);
    });

    it('never covers a box the person is typing in', () => {
        rows().innerHTML = '<input id="inline">';
        const inline = document.getElementById('inline');
        inline.focus();
        inline.dispatchEvent(new Event('input', { bubbles: true }));
        send(page());
        vi.advanceTimersByTime(SHOW_AFTER);

        expect(overlay()).toBeNull();
    });

    it('fades the page area while moving to another page', () => {
        document.dispatchEvent(new Event('livewire:navigate'));
        vi.advanceTimersByTime(SHOW_AFTER);
        expect(document.querySelector('.fi-main-ctn').hasAttribute('data-bz-loading')).toBe(true);
        expect(overlay()).not.toBeNull();

        document.dispatchEvent(new Event('livewire:navigated'));
        vi.advanceTimersByTime(MIN_SHOWN);
        expect(overlay()).toBeNull();
    });

    it('on a report with no table, changing the period fades the figures, not the dropdown', () => {
        document.body.innerHTML = `
            <main class="fi-main-ctn">
                <div wire:id="report" id="report">
                    <div class="fi-page-content">
                        <div id="form"><select id="period"><option>Today</option><option>Yesterday</option></select></div>
                        <div id="cards"></div>
                        <div id="channels"></div>
                    </div>
                </div>
            </main>`;
        const period = document.getElementById('period');
        period.focus();
        period.dispatchEvent(new Event('change', { bubbles: true }));
        const msg = send(document.getElementById('report'));

        vi.advanceTimersByTime(SHOW_AFTER);
        expect(document.getElementById('cards').hasAttribute('data-bz-loading')).toBe(true);
        expect(document.getElementById('channels').hasAttribute('data-bz-loading')).toBe(true);
        expect(document.getElementById('form').hasAttribute('data-bz-loading')).toBe(false);
        expect(overlay()).not.toBeNull();

        msg.finish();
        vi.advanceTimersByTime(MIN_SHOWN);
        expect(document.querySelectorAll('[data-bz-loading]').length).toBe(0);
        expect(overlay()).toBeNull();
    });
});
