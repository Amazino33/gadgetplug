import { afterEach, describe, expect, it, vi } from 'vitest';
import { flashLine, revealLine, scrollNeeded } from './revealLine';

const rect = (top, bottom) => ({ top, bottom, height: bottom - top, left: 0, right: 100, width: 100 });

describe('scrollNeeded', () => {
    const box = rect(100, 500);

    it('leaves a line that is already fully in view alone', () => {
        expect(scrollNeeded(box, rect(200, 256))).toBe(0);
    });

    it('scrolls down just far enough for a line below the fold', () => {
        expect(scrollNeeded(box, rect(600, 656))).toBe(156);
    });

    it('scrolls up for a line above the top', () => {
        expect(scrollNeeded(box, rect(40, 96))).toBe(-60);
    });

    it('keeps a line clear of a pinned heading and a pinned bottom bar', () => {
        // Just under the 40px heading: hidden behind it.
        expect(scrollNeeded(box, rect(120, 176), { top: 40 })).toBe(-20);
        // Above a 100px total bar, the bottom 20px of the line is behind it.
        expect(scrollNeeded(box, rect(344, 420), { bottom: 100 })).toBe(20);
    });

    it('keeps the top of a line taller than the room in view', () => {
        expect(scrollNeeded(box, rect(450, 1000))).toBe(350);
    });
});

describe('revealLine', () => {
    afterEach(() => { document.body.innerHTML = ''; });

    // page (overflow hidden) > box (scrolls) > [heading pinned on top, line]
    function setup({ lineTop, lineBottom, overflows = true }) {
        document.body.innerHTML = `
            <div id="page" style="overflow: hidden">
                <div id="box" style="overflow-y: auto">
                    <div id="head" data-pin="top"></div>
                    <div id="line"></div>
                </div>
            </div>`;
        const page = document.getElementById('page');
        const box  = document.getElementById('box');
        const line = document.getElementById('line');

        Object.defineProperty(box, 'scrollHeight', { value: overflows ? 2000 : 400 });
        Object.defineProperty(box, 'clientHeight', { value: 400 });
        box.getBoundingClientRect  = () => rect(100, 500);
        document.getElementById('head').getBoundingClientRect = () => rect(100, 140);
        line.getBoundingClientRect = () => rect(lineTop, lineBottom);
        box.scrollBy  = vi.fn();
        page.scrollBy = vi.fn();

        return { page, box, line };
    }

    it('scrolls only the box that holds the line, never the screen around it', () => {
        const { page, box, line } = setup({ lineTop: 600, lineBottom: 656 });

        expect(revealLine(line, { smooth: false })).toBe(156);
        expect(box.scrollBy).toHaveBeenCalledWith({ top: 156, behavior: 'auto' });
        expect(page.scrollBy).not.toHaveBeenCalled();
    });

    it('counts the pinned heading, so a line is not left behind it', () => {
        const { box, line } = setup({ lineTop: 110, lineBottom: 166 });

        revealLine(line, { smooth: false });

        expect(box.scrollBy).toHaveBeenCalledWith({ top: -30, behavior: 'auto' });
    });

    it('does nothing when the line is in view or nothing scrolls', () => {
        const inView = setup({ lineTop: 200, lineBottom: 256 });
        expect(revealLine(inView.line)).toBe(0);
        expect(inView.box.scrollBy).not.toHaveBeenCalled();

        const short = setup({ lineTop: 600, lineBottom: 656, overflows: false });
        expect(revealLine(short.line)).toBe(0);
    });
});

describe('flashLine', () => {
    it('runs a short colour animation where the browser has one, and is harmless where not', () => {
        const el = { animate: vi.fn() };
        flashLine(el);
        expect(el.animate).toHaveBeenCalledWith([{ backgroundColor: expect.any(String) }], expect.objectContaining({ duration: 900 }));

        expect(() => flashLine({})).not.toThrow();
        expect(() => flashLine(null)).not.toThrow();
    });
});
