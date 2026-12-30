import { describe, expect, it } from 'vitest';
import { normalisePhone, phoneMatches, phoneProblem } from './phone';

// The same cases as tests/Feature/Customers/CustomerPhoneTest.php: the till and
// the server must read a number the same way or one person becomes two.
describe('normalisePhone', () => {
    it.each(['+2348031234567', '2348031234567', '08031234567', '0803 123 4567', '+234 (803) 123-4567', '8031234567'])('reads %s', (typed) => {
        expect(normalisePhone(typed)).toBe('08031234567');
    });

    it('keeps a foreign number, and nothing as nothing', () => {
        expect(normalisePhone('+44 7700 900123')).toBe('+447700900123');
        expect(normalisePhone('  ')).toBeNull();
        expect(normalisePhone(null)).toBeNull();
    });

    it('says why a number cannot be saved', () => {
        for (const bad of ['0803123', 'n/a', '', null]) expect(phoneProblem(bad)).not.toBeNull();
        for (const good of ['+2348031234567', '+447700900123', '08031234567']) expect(phoneProblem(good)).toBeNull();
    });
});

describe('phoneMatches', () => {
    it.each(['0803', '+234803', '234803', '803 123', '4567', '+234 803 123 4567'])('finds 08031234567 from %s', (typed) => {
        expect(phoneMatches('08031234567', typed)).toBe(true);
    });

    it('does not find somebody else', () => {
        expect(phoneMatches('08031234567', '0805')).toBe(false);
        expect(phoneMatches(null, '0803')).toBe(false);
        expect(phoneMatches('08031234567', 'abc')).toBe(false);
    });
});
