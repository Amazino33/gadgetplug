import { canOwe } from './customers';

/** The ways a sale is paid, as the till names them. */
export const METHODS = [
    { key: 'cash',          label: 'Cash',     color: '#068B03' },
    { key: 'card',          label: 'POS',      color: '#3B82F6' },
    { key: 'bank_transfer', label: 'Transfer', color: '#8B5CF6' },
    // Money not collected. Red on purpose: it should never read like the other
    // three, because nothing came into the drawer.
    { key: 'debt',          label: 'Debt',     color: '#DC2626' },
];

/** Sums are done in kobo: 0.1 + 0.2 must not leave a sale unpaid. */
export const kobo = (amount) => Math.round((Number(amount) || 0) * 100);

/** A billion naira in kobo: a barcode scanned into the cash box, not money. */
const SCANNED = 1e11;

/** An amount as typed: digits and at most two decimals, nothing else. */
export const cleanAmount = (text) => {
    const [whole, ...rest] = String(text).replace(/[^\d.]/g, '').split('.');

    return rest.length ? `${whole}.${rest.join('').slice(0, 2)}` : whole;
};

/** Money in the box, from kobo: "5000", "5000.50". */
export const amountText = (k) => (k % 100 ? (k / 100).toFixed(2) : String(k / 100));

/**
 * What a split comes to, and what to record if it can be completed.
 *
 * `remaining` is in kobo and goes negative when too much was entered. More cash
 * than was due is change to hand back: it is recorded as the cash given, and the
 * change is taken off wherever cash is counted. A split where only one method was
 * used is an ordinary sale by that method.
 */
export function readSplit(amounts, total, customer) {
    const used = METHODS.filter((m) => kobo(amounts[m.key]) > 0);
    const remaining = kobo(total) - used.reduce((sum, m) => sum + kobo(amounts[m.key]), 0);
    const hasDebt = kobo(amounts.debt) > 0;
    const needsCustomer = hasDebt && !canOwe(customer);
    // Only ever out of the cash, and never to somebody who is leaving a debt.
    const cash = kobo(amounts.cash);
    const change = remaining < 0 && !hasDebt && -remaining < cash && cash < SCANNED ? -remaining : 0;
    const paid = (kobo(total) + change) / 100;
    const ready = used.length > 0 && (remaining === 0 || change > 0) && !needsCustomer;

    let result = null;

    if (ready && used.length === 1) {
        result = { paymentMethod: used[0].key, amountTendered: hasDebt ? 0 : change ? paid : total, payments: null };
    } else if (ready) {
        result = {
            paymentMethod: 'split', amountTendered: change ? paid : total,
            payments: used.map((m) => ({ method: m.key, amount: kobo(amounts[m.key]) / 100 })),
        };
    }

    return { remaining, change, hasDebt, needsCustomer, result };
}

/** The part of a sale that was left owing when it was made. */
export const owedOn = (sale) => (sale.payment_method === 'debt'
    ? Number(sale.total) || 0
    : (sale.payments ?? []).filter((p) => p.method === 'debt').reduce((sum, p) => sum + Number(p.amount), 0));
