import { useState } from 'react';
import { formatInShopTime } from '../lib/clock';
import { fmt } from '../lib/format';
import { takeBackRefusedSale } from '../lib/salesHistory';
import { groupStuck, isAnothers, messageOf, requestRetry, retryOutcome } from '../lib/stuckSales';

const plural = (n) => `${n} sale${n === 1 ? '' : 's'}`;

const quantityOf = (item) => (item.product_unit_id ? `${item.unit_qty ?? item.quantity} ${item.unit_name ?? ''}`.trim() : item.quantity);

/** What a retry came to, in a sentence. */
function describe({ sent, stuck, waiting }) {
    if (waiting > 0 && !navigator.onLine) return "You're offline. They will be sent as soon as the till is back online.";

    return [
        sent > 0 && `${plural(sent)} recorded.`,
        stuck > 0 && `${plural(stuck)} still ${stuck === 1 ? 'needs' : 'need'} fixing.`,
        waiting > 0 && `${plural(waiting)} still sending.`,
    ].filter(Boolean).join(' ');
}

// Sales that reached the server and were refused (not enough stock, a price
// below the floor) — not a connectivity problem, so sending them again changes
// nothing until the cause is fixed. Grouped by that cause, because one fix
// usually clears the whole group.
export default function StuckSalesModal({ sales, cashierId, onClose, onRetried, onReturnToCart, cartEmpty = true }) {
    const [busy, setBusy]     = useState(false);
    const [notice, setNotice] = useState(null);

    const retry = async (which) => {
        if (busy) return;

        setBusy(true);
        setNotice(null);

        const mine = which.filter((s) => !isAnothers(s, cashierId)).map((s) => s.id);

        try {
            await requestRetry(which, cashierId);
            await onRetried();
            if (mine.length > 0) setNotice(describe(await retryOutcome(mine)));
        } catch {
            setNotice('That did not go through. Nothing was lost: try again.');
        } finally {
            setBusy(false);
        }
    };

    const returnToCart = async (sale) => {
        const taken = await takeBackRefusedSale(sale.offline_id);

        if (taken) onReturnToCart(taken);
    };

    const button = 'rounded-lg bg-white dark:bg-gray-800 border px-3 py-2 text-xs font-semibold disabled:opacity-40 disabled:cursor-not-allowed';

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-sm p-4">
            <div role="dialog" aria-label="Stuck sales" className="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-lg max-h-[85vh] flex flex-col">
                <div className="flex items-center justify-between gap-3 px-5 py-4 border-b border-gray-100 dark:border-gray-800">
                    <h2 className="text-sm font-bold text-gray-800 dark:text-gray-100">
                        {sales.length > 0 ? `${plural(sales.length)} not recorded yet` : 'No stuck sales'}
                    </h2>
                    <div className="flex items-center gap-3">
                        {sales.length > 0 && (
                            <button onClick={() => retry(sales)} disabled={busy}
                                className="rounded-lg bg-[#068B03] px-4 py-2 text-xs font-bold text-white disabled:opacity-60">
                                {busy ? 'Sending…' : 'Retry all'}
                            </button>
                        )}
                        <button onClick={onClose} aria-label="Close" className="p-1 text-gray-400 hover:text-gray-600 dark:hover:text-gray-300">
                            <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>
                </div>

                <div className="overflow-y-auto px-5 py-4 space-y-5">
                    {notice && (
                        <p role="status" className="rounded-lg bg-gray-100 dark:bg-gray-800 px-3 py-2 text-xs font-semibold text-gray-700 dark:text-gray-200">{notice}</p>
                    )}

                    {sales.length > 0 ? (
                        <p className="text-xs text-gray-500 dark:text-gray-400">
                            The goods left the shop, but these sales are only saved on this till. Do not clear its data.
                        </p>
                    ) : (
                        <p className="py-6 text-center text-sm text-gray-500 dark:text-gray-400">Every sale on this till is recorded or on its way.</p>
                    )}

                    {groupStuck(sales).map((group) => (
                        <section key={group.reason} aria-label={group.title}>
                            <div className="flex items-baseline justify-between gap-3">
                                <h3 className="text-sm font-bold text-gray-800 dark:text-gray-100">{group.title}</h3>
                                <span className="shrink-0 text-xs text-gray-500 dark:text-gray-400">{plural(group.sales.length)} · {fmt(group.total)}</span>
                            </div>
                            <p className="mt-0.5 mb-2 text-xs text-gray-600 dark:text-gray-300">{group.advice}</p>

                            <div className="space-y-2">
                                {group.sales.map((sale) => {
                                    const anothers = isAnothers(sale, cashierId);
                                    const who = sale.cashier_name ?? (anothers ? 'another cashier' : null);

                                    return (
                                        <div key={sale.id} className="rounded-xl border border-red-200 dark:border-red-900/40 bg-red-50 dark:bg-red-900/10 p-3">
                                            <p className="text-sm font-semibold text-gray-800 dark:text-gray-100 break-words">
                                                {sale.items.map((i) => `${i.product_name} x${quantityOf(i)}`).join(', ')}
                                            </p>
                                            <p className="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                                                {formatInShopTime(sale.completed_at, 'en-NG')} · {fmt(sale.total)}{who && ` · by ${who}`}
                                            </p>
                                            <p className="text-xs font-medium text-red-700 dark:text-red-400 mt-1 break-words">{messageOf(sale)}</p>

                                            {anothers && (
                                                <p className="text-xs text-gray-600 dark:text-gray-300 mt-1">
                                                    {sale.retry_requested
                                                        ? `Will be sent when ${who} signs in on this till.`
                                                        : `Only ${who} can send this. Returned to the cart, it would be recorded under your name.`}
                                                </p>
                                            )}

                                            <div className="mt-2 flex flex-wrap gap-2">
                                                {!(anothers && sale.retry_requested) && (
                                                    <button onClick={() => retry([sale])} disabled={busy}
                                                        className={`${button} border-red-200 dark:border-red-900/40 text-red-700 dark:text-red-400`}>
                                                        {anothers ? 'Send when they sign in' : 'Retry'}
                                                    </button>
                                                )}
                                                <button onClick={() => returnToCart(sale)} disabled={!cartEmpty || busy}
                                                    title={cartEmpty ? undefined : 'Finish or clear the sale on screen first'}
                                                    className={`${button} border-gray-200 dark:border-gray-700 text-gray-700 dark:text-gray-300`}>
                                                    Return to cart
                                                </button>
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </section>
                    ))}

                    {sales.length > 0 && !cartEmpty && (
                        <p className="text-xs text-gray-500 dark:text-gray-400">To use Return to cart, finish or clear the sale on screen first.</p>
                    )}
                </div>
            </div>
        </div>
    );
}
