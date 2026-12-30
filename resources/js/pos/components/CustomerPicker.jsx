import { useEffect, useMemo, useRef, useState } from 'react';
import { fmt } from '../lib/format';
import { useCustomerBalance } from '../hooks/useCustomerBalance';
import { useTillCustomers } from '../hooks/useTillCustomers';
import {
    addCustomer, canOwe, customerKey, forSale, isNumber,
    recentCustomers, searchCustomers, topSpenders, updateCustomer,
} from '../lib/customers';

const WALK_IN = 'walk-in';
const sameAs = (a, b) => a === b || Boolean(a && b && a !== WALK_IN && b !== WALK_IN
    && (customerKey(a) === customerKey(b) || (a.client_ref && a.client_ref === b.client_ref)));
/** Rows drawn at once. Typing narrows it long before anyone scrolls this far. */
const LIST_MAX = 100;
const EMPTY = { name: '', phone: '', email: '' };

const SEARCH_FIELDS = [
    { key: 'name', label: 'Name', type: 'text' },
    { key: 'phone', label: 'Phone number', type: 'tel' },
    { key: 'email', label: 'Email', type: 'email' },
    // Loyalty card / customer code goes here once there are codes to find.
];

const day = (value) => (value
    ? new Date(value).toLocaleDateString('en-NG', { day: 'numeric', month: 'short', year: 'numeric' })
    : null);
const moment = (value) => new Date(value).toLocaleString('en-NG', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });

/**
 * Who the sale is for.
 *
 * Search on the left, whoever is picked on the right, and nothing touches the
 * sale until OK. The whole list is on the device (lib/customers), so it
 * behaves the same with no signal.
 *
 * It opens over the payment screen as well as over the till, and both have
 * shortcuts of their own, F12 among them, which takes the money. So while it
 * is up it hears every key first and passes none on.
 */
export default function CustomerPicker({ vendorId, current, forDebt = false, onSelect, onClose }) {
    const [rows, load] = useTillCustomers(vendorId);
    const [typed, setTyped] = useState(EMPTY);
    // Who is on the right: null, WALK_IN, or a customer.
    const [chosen, setChosen] = useState(current ?? null);
    // The row the arrow keys are on; -1 is none.
    const [active, setActive] = useState(-1);
    // 'view' | 'add' | 'edit'. Sent here to record a debt with someone whose
    // number is missing, it opens on filling that in.
    const [panel, setPanel] = useState(forDebt && current && !canOwe(current) ? 'edit' : 'view');
    const [notice, setNotice] = useState(null);
    const [saves, setSaves] = useState(0);
    const [online, setOnline] = useState(navigator.onLine);

    const boxRef = useRef(null);
    const nameRef = useRef(null);
    const listRef = useRef(null);
    const okRef = useRef(null);

    useEffect(() => {
        // On a phone the keyboard would cover the list of regulars.
        if (window.innerWidth >= 768 && panel === 'view') nameRef.current?.focus();

        const on = () => setOnline(true);
        const off = () => setOnline(false);
        window.addEventListener('online', on);
        window.addEventListener('offline', off);

        return () => {
            window.removeEventListener('online', on);
            window.removeEventListener('offline', off);
        };
    }, []); // eslint-disable-line react-hooks/exhaustive-deps

    const searching = Object.values(typed).some((value) => value.trim());

    const { sections, more } = useMemo(() => {
        const all = rows ?? [];

        if (searching) {
            const found = searchCustomers(all, typed);

            return { sections: [{ title: null, rows: found.slice(0, LIST_MAX) }], more: found.length - LIST_MAX };
        }

        const recent = recentCustomers(all, vendorId);
        const shown = new Set(recent);
        const top = topSpenders(all.filter((row) => !shown.has(row)));
        top.forEach((row) => shown.add(row));
        const rest = all.filter((row) => !shown.has(row)).sort((a, b) => a.name.localeCompare(b.name));

        return {
            sections: [
                { title: 'Recent at this till', rows: recent },
                { title: 'Top spenders', rows: top },
                { title: 'Everyone else', rows: rest.slice(0, LIST_MAX) },
            ].filter((section) => section.rows.length),
            more: rest.length - LIST_MAX,
        };
    }, [rows, typed, searching, vendorId]);

    const list = useMemo(() => [WALK_IN, ...sections.flatMap((section) => section.rows)], [sections]);

    const type = (key, value) => {
        const next = { ...typed, [key]: value };
        setTyped(next);
        setNotice(null);
        // The best match is one Enter away; Walk-in is never picked by typing.
        setActive(Object.values(next).some((v) => v.trim()) && searchCustomers(rows ?? [], next).length ? 1 : -1);
    };

    const choose = (row, index = -1) => {
        setChosen(row);
        setActive(index);
        setPanel('view');
        setNotice(null);
    };

    // The device's own row for them is fuller, and newer, than what the sale
    // carries: they may have been given a server id since.
    const person = chosen && chosen !== WALK_IN ? (rows ?? []).find((row) => sameAs(row, chosen)) ?? chosen : null;

    const confirm = () => {
        if (chosen) onSelect(forSale(person));
    };

    const move = (step) => {
        const next = Math.min(list.length - 1, Math.max(0, active + step));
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

            const row = list[active];
            if (row && !sameAs(row, chosen)) choose(row, active);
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

    let index = 0;

    return (
        <div className="fixed inset-0 z-[60]">
            <div ref={boxRef} role="dialog" aria-modal="true" aria-label="Customer"
                className="flex h-full w-full flex-col overflow-hidden bg-white dark:bg-gray-900">

                {!online && (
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
                            <Row index={0} active={active === 0} selected={chosen === WALK_IN} onClick={() => choose(WALK_IN, 0)}
                                name="Walk-in customer" detail="No name on the sale" />

                            {sections.map((section) => (
                                <div key={section.title ?? 'found'} role="group" aria-label={section.title ?? 'Matches'}>
                                    {section.title && (
                                        <p className="px-3 pb-1 pt-3 text-[11px] font-bold uppercase tracking-wide text-gray-400 dark:text-gray-500">{section.title}</p>
                                    )}
                                    {section.rows.map((row) => {
                                        const i = ++index;

                                        return (
                                            <Row key={row.key} index={i} active={active === i} selected={sameAs(row, chosen)}
                                                onClick={() => choose(row, i)} name={row.name} detail={row.phone || 'No phone number'}
                                                owes={Number(row.amount_owed) > 0 ? Number(row.amount_owed) : 0} />
                                        );
                                    })}
                                </div>
                            ))}

                            {more > 0 && (
                                <p className="px-3 py-3 text-center text-xs text-gray-400">{more} more. Type a name or number to find them.</p>
                            )}
                            {rows !== null && list.length === 1 && (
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
                                {{ view: 'Selected customer', add: 'New customer', edit: 'Edit customer' }[panel]}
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
                            <CustomerForm initial={isNumber(typed.name) && !typed.phone ? { ...typed, name: '', phone: typed.name } : typed} submitLabel="Save & select" onCancel={() => setPanel('view')}
                                onSubmit={async (fields) => {
                                    const { customer, existing } = await addCustomer(vendorId, fields);
                                    await load();
                                    saved(customer, existing ? `This number is already saved as ${customer.name}.` : null);
                                }} />
                        )}
                        {panel === 'edit' && (
                            <CustomerForm initial={person} submitLabel="Save changes" onCancel={() => setPanel('view')}
                                note={!person.id || online ? null
                                    : canOwe(person) ? 'Details already saved can only be changed with a connection.'
                                        : 'Offline: the phone number is saved here and goes up with the sale.'}
                                onSubmit={async (fields) => {
                                    const customer = await updateCustomer({ ...person, vendor_id: vendorId }, fields);
                                    await load();
                                    saved(customer, 'Saved.');
                                }} />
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
                            <Details vendorId={vendorId} customer={person} onEdit={() => { setNotice(null); setPanel('edit'); }}
                                onRemove={current && sameAs(current, chosen) ? () => onSelect(null) : null} />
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

export function Row({ index, active, selected, onClick, name, detail, owes = 0 }) {
    return (
        <button type="button" role="option" aria-selected={Boolean(selected)} data-index={index} tabIndex={-1}
            // The caret stays in the search field, so typing and arrows carry on.
            onMouseDown={(e) => e.preventDefault()}
            onClick={onClick}
            className={`flex min-h-12 w-full items-center justify-between gap-3 rounded-xl px-3 py-2 text-left
                ${selected ? 'bg-green-50 dark:bg-green-950' : active ? 'bg-gray-100 dark:bg-gray-800' : 'hover:bg-gray-50 dark:hover:bg-gray-800'}
                ${active ? 'ring-2 ring-inset ring-[#068B03]' : ''}`}>
            <span className="min-w-0">
                <span className="block truncate text-sm font-bold text-gray-800 dark:text-gray-100">{name}</span>
                <span className="block truncate text-xs text-gray-500 dark:text-gray-400">{detail}</span>
            </span>
            {owes > 0 && (
                <span className="shrink-0 rounded-full bg-red-50 px-2 py-0.5 text-[11px] font-bold text-red-700 dark:bg-red-950 dark:text-red-300">Owes {fmt(owes)}</span>
            )}
        </button>
    );
}

function Details({ vendorId, customer, onEdit, onRemove }) {
    const { owed, asOf } = useCustomerBalance(vendorId, customer);
    const hasFigures = customer.visits !== undefined;
    const limit = customer.credit_limit;

    return (
        <div>
            <p className="text-lg font-bold text-gray-800 dark:text-gray-100">{customer.name}</p>
            <p className="text-sm text-gray-500 dark:text-gray-400">{customer.phone || 'No phone number'}</p>
            {customer.email && <p className="break-all text-sm text-gray-500 dark:text-gray-400">{customer.email}</p>}
            {!customer.id && (
                <p className="mt-1 text-xs font-medium text-amber-700 dark:text-amber-400">Saved on this till. Goes up with the next sync.</p>
            )}

            <dl className="mt-3 grid grid-cols-2 gap-2">
                <Figure label="Amount owed" red={owed > 0}
                    value={owed === null ? 'Not known' : fmt(owed)} note={asOf ? `as of ${moment(asOf)}` : null} />
                <Figure label="Credit limit" value={limit === null || limit === undefined ? 'Not set' : fmt(limit)} />
                {hasFigures && (
                    <>
                        <Figure label="Total spent" value={fmt(customer.total_spent)} />
                        <Figure label="Visits" value={Number(customer.visits).toLocaleString('en-NG')} />
                        <Figure label="Last visit" value={day(customer.last_visit_at) ?? 'None yet'} />
                        <Figure label="Customer since" value={day(customer.created_at) ?? 'Not known'} />
                    </>
                )}
            </dl>

            <div className="mt-2 flex gap-2">
                <button type="button" onClick={onEdit} className="h-11 px-2 text-sm font-semibold text-[#068B03] underline-offset-2 hover:underline dark:text-green-400">Edit</button>
                {onRemove && (
                    <button type="button" onClick={onRemove} className="h-11 px-2 text-sm font-semibold text-red-600 underline-offset-2 hover:underline dark:text-red-400">Remove from sale</button>
                )}
            </div>
        </div>
    );
}

function Figure({ label, value, note = null, red = false }) {
    return (
        <div className="rounded-xl bg-white px-3 py-2 dark:bg-gray-900">
            <dt className="text-[11px] text-gray-400 dark:text-gray-500">{label}</dt>
            <dd className={`text-sm font-bold ${red ? 'text-red-600 dark:text-red-400' : 'text-gray-800 dark:text-gray-100'}`}
                style={{ fontFamily: 'Montserrat, sans-serif' }}>{value}</dd>
            {note && <dd className="text-[11px] text-gray-400 dark:text-gray-500">{note}</dd>}
        </div>
    );
}

export function CustomerForm({ initial, submitLabel, note = null, withEmail = true, onSubmit, onCancel }) {
    const [form, setForm] = useState({ name: initial.name ?? '', phone: initial.phone ?? '', email: initial.email ?? '' });
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);
    const formRef = useRef(null);
    // Set at once: a second Enter lands before the button has redrawn.
    const sending = useRef(false);

    useEffect(() => {
        // The first thing still to fill in.
        const inputs = [...formRef.current.querySelectorAll('input')];
        (inputs.find((input) => input.required && !input.value) ?? inputs[0]).focus();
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
                { key: 'phone', label: 'Phone number', type: 'tel', required: true, max: 20 },
                { key: 'email', label: 'Email (optional)', type: 'email', max: 100 },
            ].filter((field) => withEmail || field.key !== 'email').map(({ key, label, type, required, max }) => (
                <label key={key} className="block">
                    <span className="mb-1 block text-xs font-semibold text-gray-500 dark:text-gray-400">{label}</span>
                    <input type={type} required={required} maxLength={max} value={form[key]} autoComplete="off"
                        onChange={(e) => setForm((f) => ({ ...f, [key]: e.target.value }))}
                        className="h-11 w-full rounded-xl border border-gray-200 bg-white px-3 text-base text-gray-800 focus:border-[#068B03] focus:outline-none dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100 md:text-sm" />
                </label>
            ))}

            {note && <p className="text-xs text-amber-700 dark:text-amber-400">{note}</p>}
            {error && <p role="alert" className="text-xs font-semibold text-red-600 dark:text-red-400">{error}</p>}

            <div className="flex gap-2">
                <button type="submit" disabled={busy} className="h-11 flex-1 rounded-xl bg-[#068B03] text-sm font-semibold text-white hover:bg-[#057002] disabled:opacity-50">
                    {busy ? 'Saving…' : submitLabel}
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
