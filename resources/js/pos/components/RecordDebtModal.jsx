import { useEffect, useMemo, useRef, useState } from 'react';
import { useKeyboard } from '../hooks/useKeyboard';
import { useTillCustomers } from '../hooks/useTillCustomers';
import { addCustomer, canOwe, customerKey, forSale, isNumber, recentCustomers, searchCustomers, updateCustomer } from '../lib/customers';
import { fmt } from '../lib/format';
import { CustomerForm, Row } from './CustomerPicker';
import ModalShell from './ModalShell';
import { BelowCostWarning, CancelButton, DebtBalance, PayButton } from './PaymentParts';

const LIST_MAX = 30;
// A shop may have thousands: drawn a page at a time, so opening them all is quick.
const PAGE = 100;

/**
 * The whole sale owed by one customer.
 *
 * The customer picker's own list, form and saving, in one small box: search or
 * add, then save. Whoever is chosen goes on the sale only when it is saved.
 */
export default function RecordDebtModal({ total, cart, vendorId, customer: attached, onComplete, onClose }) {
    const [rows, load] = useTillCustomers(vendorId);
    const [customer, setCustomer] = useState(attached);
    // 'search' | 'add' | 'phone' (chosen, but with no number to call) | 'chosen'
    const stepFor = (c) => (!c ? 'search' : canOwe(c) ? 'chosen' : 'phone');
    const [step, setStep] = useState(stepFor(attached));
    const [query, setQuery] = useState('');
    const [active, setActive] = useState(0);
    // How many of everyone are listed; 0 while only the recent ones are.
    const [showing, setShowing] = useState(0);
    const [notice, setNotice] = useState(null);
    const [busy, setBusy] = useState(false);
    const saveRef = useRef(null);

    const everyone = useMemo(() => [...(rows ?? [])].sort((a, b) => a.name.localeCompare(b.name)), [rows]);
    const viewingAll = showing > 0 && !query.trim();
    const found = useMemo(() => {
        if (query.trim()) return searchCustomers(rows ?? [], { name: query }).slice(0, LIST_MAX);

        return showing ? everyone.slice(0, showing) : recentCustomers(rows ?? [], vendorId).slice(0, LIST_MAX);
    }, [rows, everyone, query, showing, vendorId]);

    const choose = (row, message = null) => {
        setCustomer(forSale(row));
        setStep(stepFor(row));
        setNotice(message);
    };

    // Chosen: Enter saves. Once drawn, as the button cannot take focus before.
    useEffect(() => { if (step === 'chosen') saveRef.current?.focus(); }, [step, customer]);

    useKeyboard({ Escape: onClose }, [onClose], { allowInInput: true });

    const ready = step === 'chosen' && canOwe(customer) && !busy;

    const save = async () => {
        if (!ready) return;

        setBusy(true);
        try {
            // Nothing is handed over on a credit sale, so nothing is tendered.
            await onComplete({ paymentMethod: 'debt', amountTendered: 0, payments: null, buyer: customer });
        } finally {
            setBusy(false);
        }
    };

    const onSearchKey = (e) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            setActive((i) => Math.max(0, Math.min(found.length - 1, i + (e.key === 'ArrowDown' ? 1 : -1))));
        }
        if (e.key === 'Enter') {
            // Nor let it reach the Save button this is about to focus.
            e.preventDefault();
            if (query.trim() && found[active]) choose(found[active]);
        }
    };

    return (
        <ModalShell title="Record debt" onClose={onClose}
            footer={(
                <div className="flex gap-3">
                    <CancelButton onClick={onClose} />
                    <PayButton red ref={saveRef} onClick={save} onKeyDown={(e) => { if (e.repeat) e.preventDefault(); }} disabled={!ready}>
                        {busy ? 'Saving…' : `Save as debt · ${fmt(total)}`}
                    </PayButton>
                </div>
            )}>
            <BelowCostWarning cart={cart} />

            <div className="mb-4 flex items-baseline justify-between">
                <p className="text-sm text-gray-500 dark:text-gray-400">Total</p>
                <p className="text-2xl font-extrabold text-red-600 dark:text-red-400" style={{ fontFamily: 'Montserrat, sans-serif' }}>{fmt(total)}</p>
            </div>

            {notice && <p role="status" className="mb-3 rounded-lg bg-green-50 px-3 py-2 text-xs font-medium text-green-800 dark:bg-green-950 dark:text-green-300">{notice}</p>}

            {step === 'chosen' && (
                <div className="rounded-xl border border-gray-200 px-3 py-2 dark:border-gray-700">
                    <div className="flex items-center justify-between gap-3">
                        <div className="min-w-0">
                            <p className="truncate text-sm font-bold text-gray-800 dark:text-gray-100">{customer.name}</p>
                            <p className="truncate text-xs text-gray-500 dark:text-gray-400">{customer.phone}</p>
                        </div>
                        <button type="button" onClick={() => { setStep('search'); setNotice(null); }}
                            className="h-11 shrink-0 rounded-xl px-3 text-sm font-semibold text-[#068B03] hover:bg-green-50 dark:text-green-400 dark:hover:bg-green-950">Change</button>
                    </div>
                    <DebtBalance vendorId={vendorId} customer={customer} adding={total} />
                </div>
            )}

            {step === 'search' && (
                <>
                    <input type="text" aria-label="Search customer" placeholder="Customer name or phone" autoComplete="off" autoFocus
                        value={query} onChange={(e) => { setQuery(e.target.value); setActive(0); }} onKeyDown={onSearchKey}
                        className="h-12 w-full rounded-xl border-2 border-gray-200 bg-white px-4 text-base text-gray-800 focus:border-red-500 focus:outline-none dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100" />

                    <div role="listbox" aria-label="Customers" className={`mt-2 overflow-y-auto ${viewingAll ? 'max-h-[45vh]' : 'max-h-56'}`}>
                        {!query.trim() && found.length > 0 && (
                            <p className="px-3 pb-1 pt-2 text-[11px] font-bold uppercase tracking-wide text-gray-400 dark:text-gray-500">{viewingAll ? `All customers · ${everyone.length}` : 'Recent at this till'}</p>
                        )}
                        {found.map((row, i) => (
                            <Row key={row.key} index={i} active={Boolean(query.trim()) && i === active} selected={customerKey(row) === customerKey(customer)}
                                onClick={() => choose(row)} name={row.name} detail={row.phone || 'No phone number'}
                                owes={Number(row.amount_owed) > 0 ? Number(row.amount_owed) : 0} />
                        ))}
                        {query.trim() && rows !== null && !found.length && (
                            <p className="px-3 py-4 text-center text-sm text-gray-500 dark:text-gray-400">No customer matches.</p>
                        )}
                        {viewingAll && rows !== null && !everyone.length && (
                            <p className="px-3 py-4 text-center text-sm text-gray-500 dark:text-gray-400">No customers saved yet.</p>
                        )}
                        {viewingAll && everyone.length > showing && (
                            <button type="button" onClick={() => setShowing((n) => n + PAGE)}
                                className="h-11 w-full rounded-xl text-sm font-semibold text-[#068B03] hover:bg-green-50 dark:text-green-400 dark:hover:bg-green-950">
                                Show more ({everyone.length - showing} left)
                            </button>
                        )}
                    </div>

                    <div className="mt-2 grid grid-cols-2 gap-2">
                        <button type="button" onClick={() => { setShowing(viewingAll ? 0 : PAGE); setQuery(''); setActive(0); }}
                            className="h-11 rounded-xl border border-gray-200 text-[13px] font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">
                            {viewingAll ? 'Hide list' : 'View all customers'}
                        </button>
                        <button type="button" onClick={() => setStep('add')}
                            className="h-11 rounded-xl border border-[#068B03] text-[13px] font-semibold text-[#068B03] hover:bg-green-50 dark:text-green-400 dark:hover:bg-green-950">
                            + Add new customer
                        </button>
                    </div>
                </>
            )}

            {step === 'add' && (
                <CustomerForm initial={isNumber(query) ? { phone: query } : { name: query }} withEmail={false} submitLabel="Add customer"
                    onCancel={() => setStep('search')}
                    onSubmit={async (fields) => {
                        const { customer: saved, existing } = await addCustomer(vendorId, fields);
                        await load();
                        choose(saved, existing ? `This number is already saved as ${saved.name}.` : null);
                    }} />
            )}

            {step === 'phone' && (
                <>
                    <p role="alert" className="mb-3 text-xs font-semibold text-red-700 dark:text-red-400">Add the customer&apos;s name and phone to record a debt.</p>
                    <CustomerForm initial={customer} withEmail={false} submitLabel="Save customer"
                        onCancel={() => { setCustomer(null); setStep('search'); }}
                        onSubmit={async (fields) => {
                            const saved = await updateCustomer({ ...customer, vendor_id: vendorId }, fields);
                            await load();
                            choose(saved);
                        }} />
                </>
            )}
        </ModalShell>
    );
}
