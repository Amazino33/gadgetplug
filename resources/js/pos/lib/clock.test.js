import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { clockOffset, formatInShopTime, formatShopDate, formatShopTime, recordServerTime, serverNow } from './clock';

describe('server clock', () => {
    beforeEach(() => {
        localStorage.clear();
        vi.useFakeTimers();
        // This PC's clock: an hour slow.
        vi.setSystemTime(new Date('2026-10-23T08:00:00.000Z'));
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('reads the device clock until the server has been heard from', () => {
        expect(clockOffset()).toBe(0);
        expect(serverNow().toISOString()).toBe('2026-10-23T08:00:00.000Z');
    });

    it('corrects a wrong PC clock by the gap to the server', () => {
        const sentAt = Date.now();
        recordServerTime(Date.parse('2026-10-23T09:00:00.000Z'), sentAt, sentAt);

        expect(serverNow().toISOString()).toBe('2026-10-23T09:00:00.000Z');
    });

    it('measures against the middle of the round trip', () => {
        const sentAt = Date.now() - 2000;

        // The server stamped its reply about a second after the request left.
        recordServerTime(Date.parse('2026-10-23T08:59:59.000Z'), sentAt, Date.now());

        expect(clockOffset()).toBe(3600 * 1000);
    });

    it('keeps the last good gap when a reply carries no usable time', () => {
        recordServerTime(Date.parse('2026-10-23T09:00:00.000Z'), Date.now(), Date.now());
        recordServerTime('not a time', Date.now(), Date.now());
        recordServerTime(undefined, Date.now(), Date.now());

        expect(clockOffset()).toBe(3600 * 1000);
    });
});

describe('shop time formatting', () => {
    // 23:30 UTC is already half past midnight the next day in Lagos, whatever
    // timezone the PC running the till is set to.
    const lateUtc = '2026-10-22T23:30:00.000Z';

    it('dates a sale on the Lagos calendar', () => {
        expect(formatShopDate(lateUtc, 'en-GB')).toBe('23/10/2026');
    });

    it('times a sale on the Lagos clock', () => {
        expect(formatShopTime(lateUtc, 'en-GB', { hour: '2-digit', minute: '2-digit', hour12: false })).toBe('00:30');
    });

    it('formats date and time together on the Lagos clock', () => {
        expect(formatInShopTime(lateUtc, 'en-GB')).toBe('23/10/2026, 00:30:00');
    });

    it('returns nothing for a missing or unreadable time', () => {
        expect(formatInShopTime(null, 'en-GB')).toBe('');
        expect(formatShopDate('nonsense')).toBe('');
    });
});
