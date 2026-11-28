import Icon from './Icon';
import { CONFIG } from '../lib/api';
import { nairaShort, qty } from '../lib/format';

/**
 * The stock take at a glance, always in view: which one, how far the count
 * has got, and (for those who may see cost) what is waiting in naira.
 */
export default function TopBar({ overview, unflagged, onApproveUnflagged, onRefresh, refreshing, onFinish, onCarryOver }) {
    const p = overview?.progress;
    const m = overview?.money;
    const net = m ? m.waiting.over - m.waiting.short : 0;

    return (
        <header className="shrink-0 border-b border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
            <div className="flex items-center gap-3 px-3 py-2.5 sm:px-5">
                <a href={CONFIG.listUrl} className="-ml-1 rounded-lg p-1.5 text-gray-500 hover:bg-gray-100 hover:text-gray-900 dark:hover:bg-white/10 dark:hover:text-white" aria-label="Back to stock takes" title="Back to stock takes">
                    <Icon name="back" />
                </a>

                <div className="min-w-0 flex-1">
                    <p className="truncate text-xs font-medium text-gray-500 dark:text-gray-400">
                        {CONFIG.stockTake?.reference}{overview?.storeName ? ` · ${overview.storeName}` : ''}
                        {overview && !overview.isOpen && <span className="ml-2 rounded bg-gray-100 px-1.5 py-0.5 text-[11px] font-semibold text-gray-600 dark:bg-white/10 dark:text-gray-300">Closed</span>}
                    </p>
                    <h1 className="truncate text-base font-bold text-gray-950 sm:text-lg dark:text-white">{CONFIG.stockTake?.name}</h1>
                </div>

                <button type="button" onClick={onRefresh} disabled={refreshing}
                    className="rounded-lg p-2 text-gray-500 hover:bg-gray-100 hover:text-gray-900 disabled:opacity-50 dark:hover:bg-white/10 dark:hover:text-white"
                    aria-label="Get the latest" title="Get the latest">
                    <Icon name="refresh" className={`h-5 w-5 ${refreshing ? 'animate-spin' : ''}`} />
                </button>

                {unflagged > 0 && (
                    <button type="button" onClick={onApproveUnflagged}
                        className="hidden items-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700 md:inline-flex">
                        <Icon name="sparkles" className="h-4 w-4" /> Approve all not flagged ({unflagged})
                    </button>
                )}

                {overview?.isOpen && (
                    <button type="button" onClick={onFinish}
                        className="rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-white/15 dark:text-gray-200 dark:hover:bg-white/5">
                        Finish
                    </button>
                )}
                {overview?.canCarryOver && (
                    <button type="button" onClick={onCarryOver}
                        className="rounded-lg bg-teal-600 px-3 py-2 text-sm font-semibold text-white hover:bg-teal-700">
                        <span className="hidden sm:inline">Carry leftovers into a new one</span><span className="sm:hidden">Carry over</span>
                    </button>
                )}

                <a href={CONFIG.classicUrl} className="hidden items-center gap-1 rounded-lg px-2.5 py-2 text-sm font-medium text-gray-600 hover:bg-gray-100 lg:inline-flex dark:text-gray-300 dark:hover:bg-white/10" title="The classic page: everything as before">
                    Classic view <Icon name="external" className="h-4 w-4" />
                </a>
            </div>

            {/* Progress and money: one line, never more. */}
            <div className="flex items-center gap-x-4 gap-y-1 overflow-x-auto px-3 pb-2.5 text-sm sm:px-5">
                {p ? (
                    <div className="flex shrink-0 items-center gap-2">
                        <div className="h-2 w-24 overflow-hidden rounded-full bg-gray-100 sm:w-36 dark:bg-white/10">
                            <div className="h-full rounded-full bg-teal-600" style={{ width: `${Math.min(100, p.percent)}%` }} />
                        </div>
                        <span className="whitespace-nowrap text-gray-600 dark:text-gray-300">
                            <strong className="text-gray-950 dark:text-white">{qty(p.counted)}</strong> of {qty(p.inScope)} counted · {qty(p.approved)} approved
                        </span>
                    </div>
                ) : <div className="stm-shimmer h-4 w-60" />}

                {m && (
                    <div className="flex shrink-0 items-center gap-2 text-xs sm:text-sm">
                        <span className="whitespace-nowrap rounded-md bg-red-50 px-2 py-0.5 font-semibold text-red-700 dark:bg-red-500/10 dark:text-red-300" title="Shortage waiting for a decision">Short {nairaShort(m.waiting.short)}</span>
                        <span className="whitespace-nowrap rounded-md bg-emerald-50 px-2 py-0.5 font-semibold text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300" title="Surplus waiting for a decision">Over {nairaShort(m.waiting.over)}</span>
                        <span className={`whitespace-nowrap rounded-md px-2 py-0.5 font-semibold ${net < 0 ? 'bg-red-600 text-white' : 'bg-emerald-600 text-white'}`} title="Net of what is waiting">Net {net < 0 ? '−' : '+'}{nairaShort(net)}</span>
                    </div>
                )}

                {overview?.counts?.recheck > 0 && (
                    <span className="inline-flex shrink-0 items-center gap-1 whitespace-nowrap rounded-md bg-red-600 px-2 py-0.5 text-xs font-semibold text-white">
                        <Icon name="warning" className="h-3.5 w-3.5" /> {overview.counts.recheck} need re-check
                    </span>
                )}
            </div>
        </header>
    );
}
