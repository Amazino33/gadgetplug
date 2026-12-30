import api from './api';
import { db } from './db';
import { newPublicToken } from './publicToken';
import { normalisePhone, phoneMatches, phoneProblem } from './phone';
import { clearUploadedSales } from './salesHistory';

/**
 * The shop's customers, kept whole on the till.
 *
 * Every search runs here and never on the server, so finding a regular is as
 * quick with no signal as with it. The list is downloaded once and afterwards
 * only asked for what changed, on the same timer as the products.
 *
 * Someone added here is saved here first, under a reference this till makes
 * up, and marked `pending` until the server has them. Every sale to them
 * carries that reference with their name and phone, so the sale never waits
 * for the customer nor the customer for the sale.
 */

/** Told to anything showing the list when it changes underneath. */
export const CUSTOMERS_CHANGED = 'pos:customers-changed';

const PAGE = 500;
const RECENT_MAX = 8;
/** Long enough for a slow line, short enough for someone standing there. */
const SAVE_TIMEOUT_MS = 6000;

const syncKey = (vendorId) => `pos_customers_sync:${vendorId}`;
const recentKey = (vendorId) => `pos_recent_customers:${vendorId}`;

const readJson = (key, fallback) => {
    try { return JSON.parse(localStorage.getItem(key)) ?? fallback; } catch { return fallback; }
};
const writeJson = (key, value) => {
    try { localStorage.setItem(key, JSON.stringify(value)); } catch { /* full or private: goes without */ }
};

/** The till is still signed in to this shop. */
const signedInTo = (vendorId) => {
    try {
        return Boolean(localStorage.getItem('pos_token'))
            && Number(localStorage.getItem('pos_vendor_id')) === Number(vendorId);
    } catch { return false; }
};

const changed = () => window.dispatchEvent(new Event(CUSTOMERS_CHANGED));

export const customerKey = (c) => (c?.id ? `s:${c.id}` : c?.client_ref ? `c:${c.client_ref}` : null);

const fromServer = (row) => ({ ...row, key: `s:${row.id}`, vendor_id: Number(row.vendor_id), pending: 0 });

/** Every customer of this shop on the device. */
export async function customersOf(vendorId) {
    return db.tillCustomers.where('vendor_id').equals(Number(vendorId)).toArray();
}

/** When the device's copy was last known to be right, or null if there is none. */
export const customersAsOf = (vendorId) => {
    const cursor = readJson(syncKey(vendorId), null)?.cursor;

    return cursor ? new Date(cursor * 1000).toISOString() : null;
};

// ── Keeping the copy current ─────────────────────────────────────────────────

const running = new Map();

/**
 * Brings the device's customers up to date. Never throws: offline or refused,
 * what is already here stays. Asked twice at once, it runs once.
 */
export function refreshCustomers(vendorId) {
    if (!vendorId || !navigator.onLine) return Promise.resolve(false);

    if (!running.has(vendorId)) {
        running.set(vendorId, refresh(Number(vendorId))
            .catch(() => false)
            .finally(() => running.delete(vendorId)));
    }

    return running.get(vendorId);
}

async function refresh(vendorId) {
    const since = readJson(syncKey(vendorId), null)?.cursor;

    if (!since) return downloadAll(vendorId);

    const { data } = await api.get('/customers/changes', { params: { vendor_id: vendorId, since } });

    if (data.full) return downloadAll(vendorId);

    await store(vendorId, data.cursor, async () => {
        await db.tillCustomers.bulkDelete((data.removed ?? []).map((id) => `s:${id}`));
        await put(vendorId, data.changed ?? []);
    }, Boolean(data.changed?.length || data.removed?.length));

    // Someone deleted outright is never reported as removed; holding a
    // different number of people than the server is how that shows.
    const held = (await customersOf(vendorId)).filter((row) => !row.pending).length;

    return typeof data.total === 'number' && held !== data.total ? downloadAll(vendorId) : true;
}

async function downloadAll(vendorId) {
    // The cursor before the pages, so a change made meanwhile is caught by the
    // next check rather than lost.
    const { data: head } = await api.get('/customers/changes', { params: { vendor_id: vendorId } });
    const rows = [];

    for (let after = 0; after !== null;) {
        const { data } = await api.get('/customers/all', { params: { vendor_id: vendorId, after_id: after, limit: PAGE } });
        rows.push(...data.customers);
        after = data.next ?? null;
    }

    return store(vendorId, head.cursor, async () => {
        // Everyone but those the server has not been told about yet.
        await db.tillCustomers.filter((row) => !row.pending).delete();
        await put(vendorId, rows);
    });
}

/** Saves an answer, unless the till was signed out or moved shop while waiting for it. */
async function store(vendorId, cursor, write, tell = true) {
    let saved = false;

    await db.transaction('rw', db.tillCustomers, async () => {
        if (!signedInTo(vendorId)) return;
        await write();
        saved = true;
    });

    if (saved) {
        writeJson(syncKey(vendorId), { cursor });
        if (tell) changed();
    }

    return saved;
}

/** Server rows in, and the local row of anyone who has now arrived there out. */
async function put(vendorId, rows) {
    const mine = rows.filter((row) => Number(row.vendor_id) === Number(vendorId)).map(fromServer);
    const arrived = mine.filter((row) => row.client_ref).map((row) => `c:${row.client_ref}`);
    // One edited here since is kept until pushNewCustomers has sent the edit.
    const waiting = (await db.tillCustomers.bulkGet(arrived)).filter((row) => row && !row.edited);

    await db.tillCustomers.bulkDelete(waiting.map((row) => row.key));
    await db.tillCustomers.bulkPut(mine);
}

// ── Adding and correcting ────────────────────────────────────────────────────

/** Anything the server said about it, as opposed to not having been reached. */
const refusal = (error) => (error?.response?.status === 422
    ? Object.values(error.response.data?.errors ?? {})[0]?.[0] ?? error.response.data?.message ?? 'The server refused this.'
    : null);

export async function findByPhone(vendorId, phone) {
    const number = normalisePhone(phone);

    return number ? (await customersOf(vendorId)).find((row) => row.phone === number) ?? null : null;
}

function cleaned({ name, phone, email }) {
    const fields = { name: String(name ?? '').trim(), phone: normalisePhone(phone), email: String(email ?? '').trim() || null };

    if (!fields.name) throw new Error('Enter the customer\'s name.');

    const problem = phoneProblem(fields.phone);
    if (problem) throw new Error(problem);

    if (fields.email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(fields.email)) throw new Error('That email does not look right.');

    return fields;
}

/**
 * Adds a customer, or finds the one who already has the number.
 *
 * On the device first, so it works with no signal. With one, the server is
 * given a moment to answer, because it may know the number from another till.
 *
 * @returns {Promise<{customer: object, existing: boolean}>}
 * @throws {Error} with words for the cashier, when the details cannot be saved
 */
export async function addCustomer(vendorId, details) {
    const fields = cleaned(details);
    const known = await findByPhone(vendorId, fields.phone);

    if (known) return { customer: known, existing: true };

    const client_ref = newPublicToken();
    const row = {
        key: `c:${client_ref}`, id: null, vendor_id: Number(vendorId), client_ref, ...fields,
        created_at: new Date().toISOString(), visits: 0, total_spent: 0, last_visit_at: null,
        amount_owed: 0, credit_limit: null, pending: 1,
    };

    await db.tillCustomers.put(row);
    changed();

    if (!navigator.onLine) return { customer: row, existing: false };

    try {
        const saved = await push(row);

        return { customer: saved.customer, existing: !saved.created };
    } catch (error) {
        const said = refusal(error);

        // No answer: they are saved here, and go up with the sale.
        if (!said) return { customer: row, existing: false };

        await db.tillCustomers.delete(row.key);
        changed();
        throw new Error(said);
    }
}

/** Sends one person up and swaps their local row for the server's. */
async function push(row) {
    let { data, status } = await api.post('/customers', {
        vendor_id: row.vendor_id, client_ref: row.client_ref, name: row.name, phone: row.phone, email: row.email,
    }, { timeout: SAVE_TIMEOUT_MS });

    // A sale may have introduced them before the cashier corrected a detail.
    if (row.edited) {
        ({ data } = await api.patch(`/customers/${data.id}`, { name: row.name, phone: row.phone, email: row.email }));
    }

    const saved = fromServer(data);

    await db.transaction('rw', db.tillCustomers, async () => {
        if (!signedInTo(row.vendor_id)) return;
        await db.tillCustomers.delete(row.key);
        await db.tillCustomers.put(saved);
    });
    changed();

    return { customer: saved, created: status === 201 };
}

/** Everyone added here that the server has not confirmed. */
export async function pushNewCustomers(vendorId) {
    if (!navigator.onLine) return;

    for (const row of (await customersOf(vendorId)).filter((r) => r.pending && !r.refused)) {
        try {
            await push(row);
        } catch (error) {
            // Not reached: the rest would not be either.
            if (!refusal(error)) return;

            // Refused for good. Kept, not retried; their sales still name them.
            await db.tillCustomers.update(row.key, { refused: 1 });
        }
    }
}

/**
 * Corrects a customer's details.
 *
 * Someone the server knows is corrected there, so it needs a connection: the
 * same person may be on other tills. Someone only this till knows is not.
 *
 * One thing is saved here without it: the number of someone who had none, so
 * they can be given credit with no signal. It goes up inside their sale.
 */
export async function updateCustomer(customer, details) {
    const fields = cleaned(details);
    const key = customerKey(customer);
    const other = await findByPhone(customer.vendor_id, fields.phone);

    if (other && other.key !== key) throw new Error(`That number belongs to ${other.name}.`);

    if (!customer.id) {
        await db.tillCustomers.update(key, { ...fields, edited: 1, refused: 0 });
        changed();

        return db.tillCustomers.get(key);
    }

    try {
        const { data } = await api.patch(`/customers/${customer.id}`, fields, { timeout: SAVE_TIMEOUT_MS });
        const saved = fromServer(data);

        await db.tillCustomers.put(saved);
        changed();

        return saved;
    } catch (error) {
        const row = refusal(error) ? null : await db.tillCustomers.get(key);

        if (row && phoneProblem(row.phone) && row.name === fields.name && (row.email ?? null) === fields.email) {
            await db.tillCustomers.update(key, { phone: fields.phone });
            changed();

            return db.tillCustomers.get(key);
        }

        throw new Error(refusal(error) ?? 'No connection. This change can be saved once the till is back online.');
    }
}

// ── Using them ───────────────────────────────────────────────────────────────

/** A debt is only worth writing down against someone who can be called about it. */
export const canOwe = (customer) => Boolean((customer?.id || customer?.client_ref)
    && customer.name?.trim() && !phoneProblem(customer.phone));

/** What goes on the sale: who they are, never what they owe. */
export const forSale = (row) => (row ? {
    id: row.id ?? null, client_ref: row.client_ref ?? null, vendor_id: row.vendor_id,
    name: row.name, phone: row.phone ?? null, email: row.email ?? null,
} : null);

/** The details that travel beside customer_id, for the server to match on. */
export const saleCustomerPayload = (customer) => (customer ? {
    client_ref: customer.client_ref ?? null, name: customer.name ?? null,
    phone: customer.phone ?? null, email: customer.email ?? null,
} : null);

/**
 * A sale was just rung to them: first in the recent list, and this till's
 * figures moved on, so credit given with no signal shows before it uploads.
 */
export async function noteCustomerSale(vendorId, customer, sale) {
    const key = customerKey(customer);
    if (!key) return;

    writeJson(recentKey(vendorId), [key, ...readJson(recentKey(vendorId), []).filter((k) => k !== key)].slice(0, RECENT_MAX));

    const onCredit = sale.payment_method === 'debt' ? Number(sale.total)
        : (sale.payments ?? []).filter((p) => p.method === 'debt').reduce((sum, p) => sum + Number(p.amount), 0);

    await db.tillCustomers.where('key').equals(key).modify((row) => {
        row.visits = (row.visits ?? 0) + 1;
        row.total_spent = Number(row.total_spent ?? 0) + Number(sale.total);
        row.last_visit_at = sale.completed_at;
        row.amount_owed = Number(row.amount_owed ?? 0) + onCredit;
    });
}

/** The last people served here, newest first. */
export function recentCustomers(rows, vendorId) {
    const byKey = new Map();
    for (const row of rows) {
        // Someone served before the server had them is remembered by reference.
        if (row.client_ref) byKey.set(`c:${row.client_ref}`, row);
        byKey.set(row.key, row);
    }

    return [...new Set(readJson(recentKey(vendorId), []).map((key) => byKey.get(key)).filter(Boolean))];
}

export const topSpenders = (rows, limit = RECENT_MAX) => rows
    .filter((row) => Number(row.total_spent) > 0)
    .sort((a, b) => Number(b.total_spent) - Number(a.total_spent))
    .slice(0, limit);

const plain = (text) => String(text ?? '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');

export const isNumber = (text) => /\d/.test(text) && !/[^\d\s+()-]/.test(text);

/** Customers fitting everything typed so far; the closest names first. */
export function searchCustomers(rows, { name = '', phone = '', email = '' }) {
    // The Name box has the caret first, so a number typed there is a phone.
    if (isNumber(name) && !phone.trim()) return searchCustomers(rows, { phone: name, email });

    const words = plain(name).split(/\s+/).filter(Boolean);
    const mail = plain(email).trim();

    return rows
        .filter((row) => words.every((word) => plain(row.name).includes(word))
            && (!phone.trim() || phoneMatches(row.phone, phone))
            && (!mail || plain(row.email).includes(mail)))
        .sort((a, b) => (words.length ? Number(plain(b.name).startsWith(words[0])) - Number(plain(a.name).startsWith(words[0])) : 0)
            || Number(b.total_spent ?? 0) - Number(a.total_spent ?? 0)
            || plain(a.name).localeCompare(plain(b.name)));
}

/**
 * Empties the device of people: the customers and the uploaded sales.
 *
 * At sign-out and on moving to another shop. Someone added here whom the
 * server does not have yet stays, unseen by any other shop, until this shop
 * signs in and they can go up; so do sales still waiting. Never throws.
 */
export async function clearDeviceData() {
    // First and at once: a download still running checks for its shop, and the
    // next sign-in must not think it already has the list.
    try {
        Object.keys(localStorage).filter((k) => k.startsWith('pos_customers_sync:')).forEach((k) => localStorage.removeItem(k));
    } catch { /* no storage */ }

    try { await db.tillCustomers.filter((row) => !row.pending).delete(); } catch { /* nothing to clear */ }
    try { await clearUploadedSales(); } catch { /* nothing to clear */ }
}
