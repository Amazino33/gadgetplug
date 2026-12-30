/**
 * Phone numbers, read the way the server reads them
 * (PosCustomer::normalisePhone), so a number typed at a till with no signal is
 * recognised as the customer who already has it however it was written.
 */

/** 0XXXXXXXXXX for a Nigerian number, +digits for a foreign one, null for none. */
export function normalisePhone(raw) {
    const text = String(raw ?? '').trim();
    if (!text) return null;

    const digits = text.replace(/\D/g, '');
    const foreign = text.startsWith('+') && !digits.startsWith('234');

    if (!foreign) {
        const international = digits.startsWith('234') ? digits
            : digits.startsWith('0') ? `234${digits.slice(1)}`
                : digits.length === 10 ? `234${digits}`
                    : digits;

        if (/^234\d{10}$/.test(international)) return `0${international.slice(3)}`;
    }

    if (text.startsWith('+') && digits.length >= 8 && digits.length <= 15) return `+${digits}`;

    return text;
}

/** Why this number cannot be saved, or null when it can. */
export function phoneProblem(raw) {
    const number = normalisePhone(raw);

    if (number && (/^0\d{10}$/.test(number) || /^\+\d{8,15}$/.test(number))) return null;

    return 'Enter an 11-digit number such as 08031234567, or a foreign number starting with +.';
}

/**
 * Whether what has been typed so far could be this stored number.
 *
 * Any run of digits matches anywhere in it. Typed with the country code
 * (+234803…, 234803…) it is also compared as 0803…, and without a leading 0
 * it is simply part of the number.
 */
export function phoneMatches(stored, typed) {
    const digits = String(typed ?? '').replace(/\D/g, '');
    if (!digits) return false;

    const number = String(stored ?? '').replace(/\D/g, '');
    if (!number) return false;

    return number.includes(digits)
        || (digits.startsWith('234') && number.startsWith(`0${digits.slice(3)}`));
}
