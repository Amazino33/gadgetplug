import { describe, expect, it } from 'vitest';
import { describeRefresh, refreshWait, REFRESH_COOLDOWN_MS } from './tillRefresh';
import { isNewerBuild, setRunningEntry } from './build';
import { planCatalogueChanges } from './catalogue';

describe('what the refresh button says', () => {
    it('says up to date when nothing changed', () => {
        expect(describeRefresh({ changed: 0, removed: 0 })).toBe('Up to date.');
    });

    it('counts what changed and what went', () => {
        expect(describeRefresh({ changed: 1, removed: 0 })).toBe('1 product updated.');
        expect(describeRefresh({ changed: 14, removed: 2 })).toBe('14 products updated, 2 no longer on sale.');
    });

    it('says when it reloaded in full, or could not check', () => {
        expect(describeRefresh({ full: true })).toBe('Products reloaded.');
        expect(describeRefresh(null)).toMatch(/keeps what it has/);
    });
});

describe('pressing it again too soon', () => {
    it('runs the first time, then waits out the cooldown', () => {
        expect(refreshWait(0, 1_000_000)).toBe(0);
        expect(refreshWait(1_000_000, 1_000_000 + 5_000)).toBe(REFRESH_COOLDOWN_MS - 5_000);
        expect(refreshWait(1_000_000, 1_000_000 + REFRESH_COOLDOWN_MS)).toBe(0);
    });
});

describe('applying a changes answer', () => {
    it('keeps changed rows and the removed ids', () => {
        const plan = planCatalogueChanges({ changed: [{ id: 1 }, { id: 2 }], removed: [3] });
        expect(plan.changed.map((p) => p.id)).toEqual([1, 2]);
        expect(plan.removed).toEqual([3]);
    });

    it('never drops a product it was also sent', () => {
        expect(planCatalogueChanges({ changed: [{ id: 1 }], removed: [1, 4] }).removed).toEqual([4]);
    });

    it('treats a missing list as empty', () => {
        expect(planCatalogueChanges({})).toEqual({ changed: [], removed: [] });
    });
});

describe('a new version on the server', () => {
    it('is newer only when both sides are known and differ', () => {
        setRunningEntry('https://shop.test/build/assets/main-AAAA.js');
        expect(isNewerBuild('main-AAAA.js')).toBe(false);
        expect(isNewerBuild('main-BBBB.js')).toBe(true);
        expect(isNewerBuild(null)).toBe(false);

        setRunningEntry(undefined);
        expect(isNewerBuild('main-BBBB.js')).toBe(false);
    });
});
