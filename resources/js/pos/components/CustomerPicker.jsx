import { useEffect, useMemo, useRef, useState } from 'react';
import { fmt } from '../lib/format';
import api from '../lib/api';
import { db } from '../lib/db';

const WALK_IN = 'walk-in';
const sameAs = (a, b) => a === b || Boolean(a?.id && a.id === b?.id);
/** Rows drawn at once. Typing narrows it long before anyone scrolls this far. */
const LIST_MAX = 100;
const EMPTY = { name: '', phone: '', email: '' };

const SEARCH_FIELDS = [
    { key: 'name', label: 'Name', type: 'text' },
    { key: 'phone', label: 'Phone number', type: 'tel' },
    { key: 'email', label: 'Email', type: 'email' },
];

/** The part of a number that is the same however it is written: 0803…, +234 803…, 234803… */
const bare = (phone) => String(phone ?? '').replace(/\D/g, '').replace(/^(234|0)/, '');

/** A number typed in the Name box, which has the caret first, is still a number. */
const isNumber = (text) => /\d/.test(text) && !/[^\d\s+()-]/.test(text);

const matches = (row, typed) => {
    const has = (value, wanted) => String(value ?? '').toLowerCase().includes(wanted.trim().toLowerCase());
    const phone = (wanted) => /\d/.test(wanted) && String(row.phone ?? '').replace(/\D/g, '').includes(bare(wanted));

    return (has(row.name, typed.name) || (isNumber(typed.name) && phone(typed.name)))
        && has(row.email, typed.email) && (!typed.phone.trim() || phone(typed.phone));
};

/** Not reached, as opposed to reached and refused. */
const unreachable = (error) => !error?.response;

/**
 * Who the sale is for.
 *
 * Search on the left, whoever is picked on the right, and nothing touches the
 * sale until OK. What is saved on this till shows at once; the server adds
 * anyone it knows of besides, and with no signal the saved ones are the list.
 *
 * The till behind has shortcuts of its own, F12 among them, which takes the
 * money. So while this is up it hears every key first and passes none on.
 */
export default function CustomerPicker({ vendorId, current, onSelect, onClose }) {
    // Everyone heard of so far, by id.
    const [people, setPeople] = useState(() => new Map());
    const [asking, setAsking] = useState(true);
    const [typed, setTyped] = useState(EMPTY);
    // Who is on the right: null, WALK_IN, or a customer.
    const [chosen, setChosen] = useState(current ?? null);
    // The row the arrow keys are on; -1 is none.
    const [active, setActive] = useState(-1);
    const [panel, setPanel] = useState('view'); // 'view' | 'add'
    const [notice, setNotice] = useState(null);
    const [saves, setSaves] = useState(0);
    const [reached, setReached] = useState(true);

    const boxRef = useRef(null);
    const nameRef = useRef(null);
    const listRef = useRef(null);
    const okRef = useRef(null);
    const open = useRef(true);

    const learn = (rows, fresh = true) => {
        if (!open.current) return;
        setPeople((known) => {
            const next = new Map(known);
            // The saved copy never replaces what the server has just said.
            rows.forEach((row) => { if (fresh || !next.has(row.id)) next.set(row.id, row); });

            return next;
        });
    };

    // Only the latest question decides when the wait is over.
    const question = useRef(0);
    const ask = (q) => {
        const mine = ++question.current;
        setAsking(true);

        api.get('/customers', { params: { vendor_id: vendorId, ...(q ? { q } : {}) } })
            .then(({ data }) => { learn(data); if (open.current) setReached(true); })
            .catch((error) => { if (open.current && unreachable(error)) setReached(false); })
            .finally(() => { if (open.current && mine === question.current) setAsking(false); });
    };

    useEffect(() => {
        open.current = true;
        db.customers.where('vendor_id').equals(Number(vendorId)).toArray()
            .then((rows) => learn(rows, false))
            .catch(() => { /* no storage: the server's list alone */ });
        ask('');
        // On a phone the keyboard would cover the list.
        if (window.innerWidth >= 768) nameRef.current?.focus();

        return () => { open.current = false; };
    }, [vendorId]); // eslint-disable-line react-hooks/exhaustive-deps

    // The till only holds the biggest buyers, so a search asks the server too.
    const wanted = (isNumber(typed.name) ? bare(typed.name) : typed.name.trim()) || bare(typed.phone) || typed.email.trim();
    useEffect(() => {
        if (!wanted) return undefined;
        setAsking(true);
        const wait = setTimeout(() => ask(wanted), 200);

        return () => { clearTimeout(wait); setAsking(false); };
    }, [wanted]); // eslint-disable-line react-hooks/exhaustive-deps

    const searching = Object.values(typed).some((value) => value.trim());

    const { rows, more } = useMemo(() => {
        const found = [...people.values()].filter((row) => matches(row, typed)).sort((a, b) =>
            Number(b.total_spent ?? 0) - Number(a.total_spent ?? 0) || String(a.name).localeCompare(String(b.name)));

        return { rows: found.slice(0, LIST_MAX), more: found.length - LIST_MAX };
    }, [people, typed]);

    const list = useMemo(() => [WALK_IN, ...rows], [rows]);
    // Typing puts the best match one Enter away; Walk-in is never picked by it.
    const at = active === -1 && searching && rows.length ? 1 : Math.min(active, list.length - 1);

    const type = (key, value) => {
        setTyped((now) => ({ ...now, [key]: value }));
        setNotice(null);
        setActive(-1);
    };

    const choose = (row, index = -1) => {
        setChosen(row);
        setActive(index);
        setPanel('view');
        setNotice(null);
    };

    // The list's row for them is newer than what the sale carries.
    const person = chosen && chosen !== WALK_IN ? people.get(chosen.id) ?? chosen : null;

    const confirm = () => {
        if (chosen) onSelect(person);
    };

    const move = (step) => {
        const next = Math.min(list.length - 1, Math.max(0, at + step));
        setActive(next);
        listRef.current?.querySelector(`[data-index="${next}"]`)?.scrollIntoView?.({ block: 'nearest' });
    };

    // The latest of everything, so the listener is put on once and stays the
    // first to hear a key.
    const onKey = useRef(null);
    onKey.current = (e) => {
        e.stopPropagation();

        // Reload is left to the browser; no other F-key does anything here.
        if (/^F([1-46-9]|1[0-2])$/.test(e.key)) { e.preventDefault(); return; }

        if (e.key === 'Escape') {
            e.preventDefault();
            if (panel !== 'view') { setPanel('view'); nameRef.current?.focus(); } else onClose();
            return;
        }

        if (e.key === 'Tab') { keepInside(e, boxRef.current); return; }

        // A form's own Enter and arrows are its own.
        if (panel !== 'view') return;

        if (e.key === 'ArrowDown') { e.preventDefault(); move(1); return; }
        if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); return; }

        if (e.key === 'Enter') {
            // On a button (OK, Add, Edit, Cancel…) it presses that button.
            if (document.activeElement?.tagName === 'BUTTON') return;

            e.preventDefault();
            if (e.repeat) return;

            const row = list[at];
            if (row && !sameAs(row, chosen)) choose(row, at);
            // Typed and found nobody: not the moment to confirm someone else.
            else if (row || !searching) confirm();
        }
    };

    useEffect(() => {
        const handler = (e) => onKey.current(e);
        window.addEventListener('keydown', handler, true);

        return () => window.removeEventListener('keydown', handler, true);
    }, []);

    const saved = (row, message) => {
        choose(row);
        setNotice(message);
        setSaves((n) => n + 1);
    };

    // After saving, Enter puts them on the sale. Once drawn, not on a timer:
    // OK cannot take the focus until it is enabled.
    useEffect(() => { if (saves) okRef.current?.focus(); }, [saves]);

    const add = async (fields) => {
        const name = fields.name.trim();
        const phone = fields.phone.trim();
        if (!name) throw new Error('Enter the customer\'s name.');

        try {
            // The same number written another way is the same person.
            if (bare(phone).length >= 10) {
                const { data } = await api.get('/customers', { params: { vendor_id: vendorId, q: bare(phone) } });
                const known = data.find((row) => bare(row.phone) === bare(phone));

                if (known) {
                    learn([known]);
                    saved(known, `This number is already saved as ${known.name}.`);

                    return;
                }
            }

            const { data } = await api.post('/customers', { vendor_id: vendorId, name, phone: phone || null, email: fields.email.trim() || null });
            const row = { total_spent: 0, total_transactions: 0, ...data, vendor_id: Number(vendorId) };
            // Kept on the till, so they can be found if the connection drops.
            await db.customers.put(row).catch(() => {});
            learn([row]);
            saved(row, null);
        } catch (error) {
            // Nobody can be charged without the server's id for them, so this
            // is one thing the till cannot do with no signal.
            if (error?.isAxiosError && unreachable(error)) {
                setReached(false);
                throw new Error('No connection. A new customer can be added once the till is back online.');
            }

            throw new Error(Object.values(error?.response?.data?.errors ?? {})[0]?.[0] ?? error?.response?.data?.message ?? 'This customer could not be saved.');
        }
    };

    return (
        <div className="fixed inset-0 z-[60]">
            <div ref={boxRef} role="dialog" aria-modal="true" aria-label="Customer"
                className="flex h-full w-full flex-col overflow-hidden bg-white dark:bg-gray-900">

                {!reached && (
                    <p role="status" className="shrink-0 bg-amber-100 px-4 py-2 text-center text-xs font-semibold text-amber-900 dark:bg-amber-950 dark:text-amber-200">
                        Offline — showing saved customers
                    </p>
                )}

                <div className="flex min-h-0 flex-1 flex-col md:flex-row">
                    {/* ── Search ── */}
                    <section aria-label="Search customer"
                        className={`min-h-0 flex-1 flex-col md:flex md:border-r md:border-gray-100 md:dark:border-gray-800 ${panel === 'view' ? 'flex' : 'hidden'}`}>
                        <div className="shrink-0 px-4 pt-4 md:px-5">
                            <h2 className="mb-3 text-lg font-bold text-gray-800 dark:text-gray-100">Search customer</h2>
                            <div className="grid grid-cols-2 gap-2 md:grid-cols-1">
                                {SEARCH_FIELDS.map(({ key, label, type: inputType }) => (
                                    <label key={key} className={`relative block ${key === 'name' ? 'col-span-2 md:col-span-1' : ''}`}>
                                        <SearchIcon />
                                        <input
                                            ref={key === 'name' ? nameRef : undefined}
                                            type={inputType}
                                            aria-label={label}
                                            placeholder={label}
                                            value={typed[key]}
                                            onChange={(e) => type(key, e.target.value)}
                                            autoComplete="off"
                                            className="h-11 w-full rounded-xl border border-gray-200 bg-white pl-9 pr-3 text-base text-gray-800 focus:border-[#068B03] focus:outline-none dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100 md:text-sm"
                                        />
                                    </label>
                                ))}
                            </div>
                        </div>

                        <div ref={listRef} role="listbox" aria-label="Customers" className="mt-3 min-h-0 flex-1 overflow-y-auto px-2 pb-3 md:px-3">
                            <Row index={0} active={at === 0} selected={chosen === WALK_IN} onClick={() => choose(WALK_IN, 0)}
                                name="Walk-in customer" detail="No name on the sale" />

                            {rows.map((row, i) => (
                                <Row key={row.id} index={i + 1} active={at === i + 1} selected={sameAs(row, chosen)}
                                    onClick={() => choose(row, i + 1)} name={row.name} detail={row.phone || 'No phone number'} />
                            ))}

                            {more > 0 && (
                                <p className="px-3 py-3 text-center text-xs text-gray-400">{more} more. Type a name or number to find them.</p>
                            )}
                            {asking && rows.length === 0 && (
                                <p className="px-3 py-6 text-center text-sm text-gray-400">{searching ? 'Searching…' : 'Loading customers…'}</p>
                            )}
                            {!asking && rows.length === 0 && (
                                <p className="px-3 py-6 text-center text-sm text-gray-400">
                                    {searching ? 'No customer matches. You can add them as new.' : 'No customers saved yet. Add the first one.'}
                                </p>
                            )}
                        </div>
                    </section>

                    {/* ── Selected ── */}
                    <section aria-label="Selected customer"
                        className={`flex flex-col overflow-y-auto border-t border-gray-100 bg-gray-50 p-4 dark:border-gray-800 dark:bg-gray-950 md:min-h-0 md:max-h-none md:flex-1 md:border-t-0 md:p-5
                            ${panel === 'view' ? 'max-h-[42%] shrink-0 md:shrink' : 'min-h-0 flex-1'}`}>
                        <div className="mb-3 flex items-center justify-between gap-3">
                            <h2 className="text-lg font-bold text-gray-800 dark:text-gray-100">
                                {panel === 'add' ? 'New customer' : 'Selected customer'}
                            </h2>
                            {panel === 'view' && (
                                <button type="button" onClick={() => { setNotice(null); setPanel('add'); }}
                                    className="h-11 rounded-xl bg-[#068B03] px-4 text-sm font-semibold text-white hover:bg-[#057002]">
                                    + Add new customer
                                </button>
                            )}
                        </div>

                        {notice && (
                            <p role="status" className="mb-3 rounded-lg bg-green-50 px-3 py-2 text-xs font-medium text-green-800 dark:bg-green-950 dark:text-green-300">{notice}</p>
                        )}

                        {panel === 'add' && (
                            <CustomerForm initial={isNumber(typed.name) && !typed.phone ? { ...typed, name: '', phone: typed.name } : typed} onSubmit={add} onCancel={() => setPanel('view')} />
                        )}
                        {panel === 'view' && (!chosen ? (
                            <div className="flex flex-1 flex-col items-center justify-center gap-1 py-3 text-center">
                                <svg className="mb-1 h-9 w-9 text-gray-300 dark:text-gray-600 md:mb-3 md:h-20 md:w-20" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                    <circle cx="12" cy="12" r="9" strokeWidth={1.8} />
                                    <path strokeLinecap="round" strokeWidth={2} d="M12 11v5m0-8.5v.01" />
                                </svg>
                                <p className="font-semibold text-gray-700 dark:text-gray-200 md:text-xl">Customer not selected</p>
                                <p className="text-sm text-gray-400">Select customer from the list</p>
                            </div>
                        ) : chosen === WALK_IN ? (
                            <div className="flex flex-1 flex-col items-center justify-center py-3 text-center">
                                <p className="font-semibold text-gray-700 dark:text-gray-200">Walk-in customer</p>
                                <p className="text-sm text-gray-400">The sale will have no customer on it.</p>
                            </div>
                        ) : (
                            <Details vendorId={vendorId} customer={person} onRemove={current && sameAs(current, chosen) ? () => onSelect(null) : null} />
                        ))}
                    </section>
                </div>

                <footer className="flex shrink-0 justify-end gap-3 border-t border-gray-100 px-4 py-3 dark:border-gray-800 md:px-5">
                    <button type="button" ref={okRef} onClick={confirm} disabled={!chosen || panel !== 'view'}
                        className="h-11 min-w-28 flex-1 rounded-xl bg-[#068B03] px-6 text-sm font-bold text-white hover:bg-[#057002] disabled:bg-gray-200 disabled:text-gray-400 dark:disabled:bg-gray-700 dark:disabled:text-gray-500 md:flex-none">
                        OK
                    </button>
                    <button type="button" onClick={onClose}
                        className="h-11 min-w-28 flex-1 rounded-xl bg-red-600 px-6 text-sm font-bold text-white hover:bg-red-700 md:flex-none">
                        Cancel
                    </button>
                </footer>
            </div>
        </div>
    );
}

function Row({ index, active, selected, onClick, name, detail }) {
    return (
        <button type="button" role="option" aria-selected={Boolean(selected)} data-index={index} tabIndex={-1}
            // The caret stays in the search field, so typing and arrows carry on.
            onMouseDown={(e) => e.preventDefault()}
            onClick={onClick}
            className={`flex min-h-12 w-full items-center rounded-xl px-3 py-2 text-left
                ${selected ? 'bg-green-50 dark:bg-green-950' : active ? 'bg-gray-100 dark:bg-gray-800' : 'hover:bg-gray-50 dark:hover:bg-gray-800'}
                ${active ? 'ring-2 ring-inset ring-[#068B03]' : ''}`}>
            <span className="min-w-0">
                <span className="block truncate text-sm font-bold text-gray-800 dark:text-gray-100">{name}</span>
                <span className="block truncate text-xs text-gray-500 dark:text-gray-400">{detail}</span>
            </span>
        </button>
    );
}

function Details({ vendorId, customer, onRemove }) {
    const [owed, setOwed] = useState(); // undefined until answered, null when it cannot be

    useEffect(() => {
        let live = true;
        setOwed(undefined);
        api.get(`/customers/${customer.id}/outstanding`, { params: { vendor_id: vendorId } })
            .then(({ data }) => { if (live) setOwed(Number(data.outstanding) || 0); })
            .catch(() => { if (live) setOwed(null); });

        return () => { live = false; };
    }, [vendorId, customer.id]);

    return (
        <div>
            <p className="text-lg font-bold text-gray-800 dark:text-gray-100">{customer.name}</p>
            <p className="text-sm text-gray-500 dark:text-gray-400">{customer.phone || 'No phone number'}</p>
            {customer.email && <p className="break-all text-sm text-gray-500 dark:text-gray-400">{customer.email}</p>}

            <dl className="mt-3 grid grid-cols-2 gap-2">
                <Figure label="Amount owed" red={owed > 0} value={owed === undefined ? 'Checking…' : owed === null ? 'Not known' : fmt(owed)} />
                {customer.total_spent !== undefined && <Figure label="Total spent" value={fmt(Number(customer.total_spent) || 0)} />}
                {customer.total_transactions !== undefined && <Figure label="Visits" value={Number(customer.total_transactions ?? 0).toLocaleString('en-NG')} />}
            </dl>

            {onRemove && (
                <button type="button" onClick={onRemove} className="mt-2 h-11 px-2 text-sm font-semibold text-red-600 underline-offset-2 hover:underline dark:text-red-400">Remove from sale</button>
            )}
        </div>
    );
}

function Figure({ label, value, red = false }) {
    return (
        <div className="rounded-xl bg-white px-3 py-2 dark:bg-gray-900">
            <dt className="text-[11px] text-gray-400 dark:text-gray-500">{label}</dt>
            <dd className={`text-sm font-bold ${red ? 'text-red-600 dark:text-red-400' : 'text-gray-800 dark:text-gray-100'}`}
                style={{ fontFamily: 'Montserrat, sans-serif' }}>{value}</dd>
        </div>
    );
}

function CustomerForm({ initial, onSubmit, onCancel }) {
    const [form, setForm] = useState({ name: initial.name, phone: initial.phone, email: initial.email });
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);
    const formRef = useRef(null);
    // Set at once: a second Enter lands before the button has redrawn.
    const sending = useRef(false);

    useEffect(() => {
        // The first thing still to fill in.
        const inputs = [...formRef.current.querySelectorAll('input')];
        (inputs.find((input) => !input.value) ?? inputs[0]).focus();
    }, []);

    const submit = async (e) => {
        e.preventDefault();
        if (sending.current) return;

        sending.current = true;
        setBusy(true);
        setError(null);

        try {
            await onSubmit(form);
        } catch (problem) {
            setError(problem.message);
            sending.current = false;
            setBusy(false);
        }
    };

    return (
        <form ref={formRef} onSubmit={submit} noValidate className="space-y-3">
            {[
                { key: 'name', label: 'Name', type: 'text', required: true, max: 100 },
                { key: 'phone', label: 'Phone number', type: 'tel', max: 20 },
                { key: 'email', label: 'Email (optional)', type: 'email', max: 100 },
            ].map(({ key, label, type, required, max }) => (
                <label key={key} className="block">
                    <span className="mb-1 block text-xs font-semibold text-gray-500 dark:text-gray-400">{label}</span>
                    <input type={type} required={required} maxLength={max} value={form[key]} autoComplete="off"
                        onChange={(e) => setForm((f) => ({ ...f, [key]: e.target.value }))}
                        className="h-11 w-full rounded-xl border border-gray-200 bg-white px-3 text-base text-gray-800 focus:border-[#068B03] focus:outline-none dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100 md:text-sm" />
                </label>
            ))}

            {error && <p role="alert" className="text-xs font-semibold text-red-600 dark:text-red-400">{error}</p>}

            <div className="flex gap-2">
                <button type="submit" disabled={busy} className="h-11 flex-1 rounded-xl bg-[#068B03] text-sm font-semibold text-white hover:bg-[#057002] disabled:opacity-50">
                    {busy ? 'Saving…' : 'Save & select'}
                </button>
                <button type="button" onClick={onCancel} className="h-11 rounded-xl border border-gray-200 px-4 text-sm font-semibold text-gray-600 dark:border-gray-700 dark:text-gray-300">Back</button>
            </div>
        </form>
    );
}

function SearchIcon() {
    return (
        <svg className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
            <circle cx="11" cy="11" r="7" strokeWidth={2} />
            <path strokeLinecap="round" strokeWidth={2} d="M20 20l-3.5-3.5" />
        </svg>
    );
}

/** Tab goes round inside the panel, never out to the till behind it. */
function keepInside(e, box) {
    const stops = [...(box?.querySelectorAll('input, button') ?? [])].filter((el) => !el.disabled && el.tabIndex !== -1);
    if (!stops.length) return;

    const at = stops.indexOf(document.activeElement);
    const edge = e.shiftKey ? at <= 0 : at === -1 || at === stops.length - 1;

    if (edge) {
        e.preventDefault();
        stops[e.shiftKey ? stops.length - 1 : 0].focus();
    }
}
