import { useCustomerBalance } from '../hooks/useCustomerBalance';
import { belowCostLines } from '../lib/belowCost';
import { fmt } from '../lib/format';

/** What the payment windows share. */

/**
 * Enter completes the sale from anywhere in the window, except on a button
 * that says something else: on Cancel it cancels. Held down it does nothing,
 * or the Enter that opened the window would also take the money.
 */
export const onEnter = (complete) => (e) => {
    if (e.repeat) return;

    const other = document.activeElement?.closest?.('[data-own-enter]');
    if (other) other.click(); else complete();
};

/** Lines that sell at or below what they cost: told before the money is taken, never blocked. */
export function BelowCostWarning({ cart }) {
    const lines = belowCostLines(cart);
    if (!lines.length) return null;

    return (
        <div role="alert" className="mb-4 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300">
            <p className="font-bold">
                ⚠ {lines.length === 1 ? 'This item sells' : `${lines.length} items sell`} at or below what {lines.length === 1 ? 'it costs' : 'they cost'} the shop
            </p>
            <ul className="mt-1 list-disc pl-4">
                {lines.map((line, i) => (
                    <li key={i}>{line.name}{line.unit_name ? ` (${line.unit_name})` : ''} at {fmt(line.price)}</li>
                ))}
            </ul>
            <p className="mt-1">Check the unit and the price. If they are right, carry on.</p>
        </div>
    );
}

/** What they will owe. For the cashier to judge by; it never stops the sale. */
export function DebtBalance({ vendorId, customer, adding }) {
    const { owed, asOf } = useCustomerBalance(vendorId, customer);

    if (owed === null) return <p className="text-xs text-gray-500 dark:text-gray-400">Current balance not known.</p>;
    if (owed <= 0) return <p className="text-xs text-gray-500 dark:text-gray-400">Owes nothing now.</p>;

    return (
        <p className="text-xs text-red-700 dark:text-red-400">
            Already owing {fmt(owed)}. This takes them to {fmt(owed + adding)}.
            {asOf && ` (as of ${new Date(asOf).toLocaleString('en-NG', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' })})`}
        </p>
    );
}

export function CancelButton({ onClick }) {
    return (
        <button type="button" data-own-enter onClick={onClick}
            className="h-12 shrink-0 rounded-xl border border-gray-200 px-5 text-sm font-semibold text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-gray-800">
            Cancel
        </button>
    );
}

export function PayButton({ red = false, ...props }) {
    return (
        <button type="button" {...props}
            className={`h-12 min-w-0 flex-1 rounded-xl px-3 text-sm font-bold text-white transition-all active:scale-[0.98] disabled:cursor-not-allowed disabled:bg-gray-200 disabled:text-gray-400 dark:disabled:bg-gray-700 dark:disabled:text-gray-500
                ${red ? 'bg-red-600 hover:bg-red-700' : 'bg-[#068B03] hover:bg-[#057002]'}`} />
    );
}
