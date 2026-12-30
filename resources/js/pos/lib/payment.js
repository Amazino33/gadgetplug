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

export const methodLabel = (key) => METHODS.find((m) => m.key === key)?.label ?? key;

/** Sums are done in kobo: 0.1 + 0.2 must not leave a sale unpaid. */
export const kobo = (amount) => Math.round((Number(amount) || 0) * 100);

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
 * `remaining` is in kobo and goes negative when too much was entered. A split
 * where only one method was used is an ordinary sale by that method.
 */
export function readSplit(amounts, total, customer) {
    const used = METHODS.filter((m) => kobo(amounts[m.key]) > 0);
    const remaining = kobo(total) - used.reduce((sum, m) => sum + kobo(amounts[m.key]), 0);
    const hasDebt = kobo(amounts.debt) > 0;
    const needsCustomer = hasDebt && !canOwe(customer);
    const ready = used.length > 0 && remaining === 0 && !needsCustomer;

    let result = null;

    if (ready && used.length === 1) {
        result = { paymentMethod: used[0].key, amountTendered: hasDebt ? 0 : total, payments: null };
    } else if (ready) {
        result = {
            paymentMethod: 'split', amountTendered: total,
            payments: used.map((m) => ({ method: m.key, amount: kobo(amounts[m.key]) / 100 })),
        };
    }

    return { remaining, hasDebt, needsCustomer, result };
}

/** The part of a sale that was left owing when it was made. */
export const owedOn = (sale) => (sale.payment_method === 'debt'
    ? Number(sale.total) || 0
    : (sale.payments ?? []).filter((p) => p.method === 'debt').reduce((sum, p) => sum + Number(p.amount), 0));
