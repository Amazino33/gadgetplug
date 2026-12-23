import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { isNewerBuild, reloadIfNewerTill, setRunningEntry } from './build';

// A new till goes live at the next sign-in: the sign-in screen loads it,
// online only, and once per new bundle (never a reload loop).

const page = (entry) => `<html><head><script type="module" src="https://bizac.test/build/assets/${entry}"></script></head></html>`;

beforeEach(() => {
    sessionStorage.clear();
    setRunningEntry('https://bizac.test/build/assets/main-OLD111.js');
});

afterEach(() => {
    vi.restoreAllMocks();
});

describe('the till updates itself at sign-in', () => {
    it('loads the newer till when the server serves one', async () => {
        vi.spyOn(globalThis, 'fetch').mockResolvedValue({ ok: true, text: async () => page('main-NEW222.js') });
        const reload = vi.fn();

        expect(await reloadIfNewerTill(reload)).toBe(true);
        expect(reload).toHaveBeenCalledOnce();
    });

    it('does nothing when the till is already the newest', async () => {
        vi.spyOn(globalThis, 'fetch').mockResolvedValue({ ok: true, text: async () => page('main-OLD111.js') });
        const reload = vi.fn();

        expect(await reloadIfNewerTill(reload)).toBe(false);
        expect(reload).not.toHaveBeenCalled();
    });

    it('reloads once per new bundle, never in a loop', async () => {
        vi.spyOn(globalThis, 'fetch').mockResolvedValue({ ok: true, text: async () => page('main-NEW222.js') });
        const reload = vi.fn();

        await reloadIfNewerTill(reload);
        await reloadIfNewerTill(reload);
        expect(reload).toHaveBeenCalledOnce();
    });

    it('offline, or the server not answering: stays as it is', async () => {
        vi.spyOn(globalThis, 'fetch').mockRejectedValue(new TypeError('Failed to fetch'));
        const reload = vi.fn();

        expect(await reloadIfNewerTill(reload)).toBe(false);
        expect(reload).not.toHaveBeenCalled();
        expect(isNewerBuild(null)).toBe(false);
    });
});
