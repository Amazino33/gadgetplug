import { useState } from 'react';
import { useKeyboard } from '../hooks/useKeyboard';
import { fmt } from '../lib/format';
import { cleanAmount, kobo, methodLabel } from '../lib/payment';
import ModalShell from './ModalShell';
import { CancelButton, onEnter, PayButton } from './PaymentParts';

/** Longer than any sale's cash: a barcode scanned into the box, not money. */
const TOO_LONG = 9;

/**
 * Cash, POS or Transfer for the whole sale: what and how much, then done.
 *
 * Cash given is optional. Left empty, the customer paid exactly the total.
 */
export default function ConfirmPaymentModal({ method, total, cart, onComplete, onClose }) {
    const [given, setGiven] = useState('');
    const [busy, setBusy] = useState(false);

    const label = methodLabel(method);
    const scanned = given.split('.')[0].length > TOO_LONG;
    const change = given ? kobo(given) - kobo(total) : 0;
    const ready = !busy && !scanned && change >= 0;

    const complete = async () => {
        if (!ready) return;

        setBusy(true);
        try {
            await onComplete({ paymentMethod: method, amountTendered: given ? Number(given) : total, payments: null });
        } finally {
            setBusy(false);
        }
    };

    useKeyboard({
        Enter: onEnter(complete),
        Escape: onClose,
    }, [given, busy, total], { allowInInput: true });

    return (
        <ModalShell title={`${label} payment`} onClose={onClose} maxWidth="max-w-sm"
            footer={(
                <div className="flex gap-3">
                    <CancelButton onClick={onClose} />
                    <PayButton onClick={complete} disabled={!ready}>{busy ? 'Saving…' : 'Complete sale'}</PayButton>
                </div>
            )}>

            <div className="py-2 text-center">
                <p className="text-sm font-semibold text-gray-500 dark:text-gray-400">{label}</p>
                <p className="text-4xl font-extrabold text-gray-900 dark:text-gray-100" style={{ fontFamily: 'Montserrat, sans-serif' }}>{fmt(total)}</p>
            </div>

            {method === 'cash' && (
                <div className="mt-3">
                    <label className="block">
                        <span className="mb-1 block text-xs font-semibold text-gray-500 dark:text-gray-400">Cash given (optional)</span>
                        <input type="text" inputMode="decimal" autoComplete="off" value={given}
                            // On a phone the keyboard would cover the button.
                            autoFocus={window.innerWidth >= 768}
                            onChange={(e) => setGiven(cleanAmount(e.target.value))}
                            placeholder="Exact amount"
                            className="h-12 w-full rounded-xl border-2 border-gray-200 bg-white px-4 text-center text-xl font-bold text-gray-800 focus:border-[#068B03] focus:outline-none dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100" />
                    </label>
                    {given && (
                        <p role="status" className={`mt-2 text-center text-lg font-bold ${ready || busy ? 'text-[#068B03] dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>
                            {scanned ? 'That amount is too large' : change < 0 ? `Short by ${fmt(-change / 100)}` : `Change ${fmt(change / 100)}`}
                        </p>
                    )}
                </div>
            )}
        </ModalShell>
    );
}
