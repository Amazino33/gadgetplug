import { useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { useKeyboard } from '../hooks/useKeyboard';
import { fmt } from '../lib/format';
import { amountText, cleanAmount, kobo, METHODS, readSplit } from '../lib/payment';
import CustomerPicker from './CustomerPicker';
import ModalShell from './ModalShell';
import { BelowCostWarning, CancelButton, DebtBalance, onEnter, PayButton } from './PaymentParts';

/**
 * One sale paid more than one way, or in cash that needs change.
 *
 * Tapping an empty method puts what is left on it, still open to change. The
 * customer is optional until some of it is a debt. Whoever is picked here goes
 * on the sale only when it completes, so cancelling leaves the cart as it was.
 */
export default function SplitPaymentModal({ total, cart, vendorId, customer: attached, allowDebt, onComplete, onClose }) {
    const [amounts, setAmounts] = useState({});
    const [customer, setCustomer] = useState(attached);
    const [picking, setPicking] = useState(false);
    const [busy, setBusy] = useState(false);
    const inputs = useRef({});

    const { remaining, change, hasDebt, needsCustomer, result } = readSplit(amounts, total, customer);
    const set = (key, value) => setAmounts((now) => ({ ...now, [key]: value }));

    const tap = (key) => {
        const box = inputs.current[key];

        box?.focus();
        if (!amounts[key] && remaining > 0) {
            // Selected, so typing replaces it. Drawn and selected before the
            // next key can land: any later and the first digits typed are lost.
            flushSync(() => set(key, amountText(remaining)));
            box?.select();
        }
    };

    const complete = async () => {
        if (!result || busy) return;

        setBusy(true);
        try {
            await onComplete({ ...result, buyer: customer });
        } finally {
            setBusy(false);
        }
    };

    useKeyboard({
        Enter: onEnter(complete),
        Escape: onClose,
        F6: () => setPicking(true),
    }, [amounts, customer, busy, total], { allowInInput: true });

    const state = remaining === 0 || change > 0 ? 'text-[#068B03] dark:text-green-400' : remaining < 0 ? 'text-red-600 dark:text-red-400' : 'text-[#F97316]';

    return (
        <>
            <ModalShell title="Split payment" onClose={onClose}
                footer={(
                    <div className="flex gap-3">
                        <CancelButton onClick={onClose} />
                        <PayButton onClick={complete} disabled={!result || busy}>{busy ? 'Saving…' : 'Complete sale'}</PayButton>
                    </div>
                )}>
                <div className="sticky -top-4 z-10 -mx-5 -mt-4 mb-4 grid grid-cols-2 border-b border-gray-100 bg-gray-50 px-5 py-3 dark:border-gray-800 dark:bg-gray-950">
                    <div>
                        <p className="text-xs text-gray-500 dark:text-gray-400">Total</p>
                        <p className="text-xl font-extrabold text-gray-900 dark:text-gray-100" style={{ fontFamily: 'Montserrat, sans-serif' }}>{fmt(total)}</p>
                    </div>
                    <div className="text-right" role="status">
                        <p className="text-xs text-gray-500 dark:text-gray-400">{change > 0 ? 'Change to give' : remaining < 0 ? 'Too much by' : 'Remaining'}</p>
                        <p className={`text-xl font-extrabold ${state}`} style={{ fontFamily: 'Montserrat, sans-serif' }}>{fmt(Math.abs(remaining) / 100)}</p>
                    </div>
                </div>

                <BelowCostWarning cart={cart} />

                <div className="space-y-2">
                    {METHODS.filter((m) => allowDebt || m.key !== 'debt').map((m) => {
                        const on = kobo(amounts[m.key]) > 0;

                        return (
                            <div key={m.key} data-method={m.key} onClick={() => tap(m.key)}
                                className="flex cursor-pointer items-center gap-3 rounded-xl border-2 border-gray-200 px-3 py-1.5 dark:border-gray-700"
                                style={on ? { borderColor: m.color } : undefined}>
                                <span className="flex-1 text-sm font-bold text-gray-700 dark:text-gray-200" style={on ? { color: m.color } : undefined}>
                                    {m.label}
                                    {m.key === 'cash' && <span className="block text-[11px] font-normal text-gray-500 dark:text-gray-400">Type cash given to see change</span>}
                                </span>
                                <input ref={(el) => { inputs.current[m.key] = el; }} type="text" inputMode="decimal" autoComplete="off"
                                    aria-label={`${m.label} amount`} placeholder="0" value={amounts[m.key] ?? ''}
                                    onChange={(e) => set(m.key, cleanAmount(e.target.value))}
                                    className="h-10 w-40 rounded-lg border border-gray-200 bg-white px-3 text-right text-base font-bold text-gray-800 focus:border-gray-400 focus:outline-none dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100" />
                            </div>
                        );
                    })}
                </div>

                <div className={`mt-4 rounded-xl border px-3 py-2 ${needsCustomer ? 'border-red-300 bg-red-50 dark:border-red-900 dark:bg-red-950/40' : 'border-gray-200 dark:border-gray-700'}`}>
                    <div className="flex items-center justify-between gap-3">
                        <div className="min-w-0">
                            <p className="truncate text-sm font-semibold text-gray-800 dark:text-gray-100">{customer ? customer.name : 'No customer'}</p>
                            <p className="truncate text-xs text-gray-500 dark:text-gray-400">{customer ? customer.phone || 'No phone number' : hasDebt ? 'Needed for the debt' : 'Optional'}</p>
                        </div>
                        <button type="button" data-own-enter onClick={() => setPicking(true)}
                            className={`h-11 shrink-0 rounded-xl px-4 text-sm font-bold ${needsCustomer ? 'bg-red-600 text-white hover:bg-red-700' : 'text-[#068B03] hover:bg-green-50 dark:text-green-400 dark:hover:bg-green-950'}`}>
                            {!customer ? 'Add customer' : needsCustomer ? 'Add phone number' : 'Change'}
                        </button>
                    </div>
                    {needsCustomer && (
                        <p role="alert" className="mt-1 text-xs font-semibold text-red-700 dark:text-red-400">Add the customer&apos;s name and phone to record a debt.</p>
                    )}
                    {hasDebt && !needsCustomer && <DebtBalance vendorId={vendorId} customer={customer} adding={kobo(amounts.debt) / 100} />}
                </div>
            </ModalShell>

            {picking && (
                <CustomerPicker vendorId={vendorId} current={customer} forDebt={hasDebt}
                    onSelect={(c) => { setCustomer(c); setPicking(false); }}
                    onClose={() => setPicking(false)} />
            )}
        </>
    );
}
