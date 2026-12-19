import { useEffect, useState } from 'react';
import Icon from './Icon';
import { gap, gapTone, naira, qty, when } from '../lib/format';
import { STATUS } from '../lib/tabs';

/**
 * One count, everything needed to decide it, and the decision itself: the
 * three figures large, anything to watch, the other count of a recount pair,
 * then what happened (the story) underneath. On a phone the buttons sit at
 * the bottom of the screen, under the thumb.
 */
export default function Detail({ row, story, position, busy, onApprove, onReject, onRecount, onRecheck, onBack, onPrev, onNext }) {
    const [note, setNote] = useState('');

    useEffect(() => setNote(''), [row?.id]);

    if (!row) {
        return (
            <div className="flex flex-1 flex-col items-center justify-center gap-2 p-8 text-center text-gray-500 dark:text-gray-400">
                <p className="text-base font-medium">Pick a count on the left.</p>
                <p className="text-sm">Use ↑ ↓ to move, <Key>A</Key> to approve, <Key>R</Key> to reject.</p>
            </div>
        );
    }

    const noteMissing = row.needsNote && note.trim() === '';
    const reason = whyNot(row);

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            {/* Phone: back to the list, and where this is in it. */}
            <div className="flex shrink-0 items-center gap-2 border-b border-gray-200 px-2 py-2 md:hidden dark:border-white/10">
                <button type="button" onClick={onBack} className="rounded-lg p-2 text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/10" aria-label="Back to the list">
                    <Icon name="back" />
                </button>
                <span className="flex-1 text-sm text-gray-500 dark:text-gray-400">{position}</span>
                <button type="button" onClick={onPrev} className="rounded-lg p-2 text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/10" aria-label="Previous"><Icon name="chevronLeft" /></button>
                <button type="button" onClick={onNext} className="rounded-lg p-2 text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/10" aria-label="Next"><Icon name="chevronRight" /></button>
            </div>

            <div className="min-h-0 flex-1 overflow-y-auto">
                <div className="space-y-4 p-4 sm:p-6">
                    <div>
                        <div className="flex items-start gap-2">
                            <h2 className="flex-1 text-xl font-bold leading-snug text-gray-950 dark:text-white">{row.product}</h2>
                            <span className={`mt-1 shrink-0 rounded-md px-2 py-0.5 text-xs font-semibold ${STATUS[row.status]?.[1]}`}>{STATUS[row.status]?.[0]}</span>
                        </div>
                        <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
                            {[row.aisles?.join(', '), row.counter && `counted by ${row.counter}`, when(row.countedAt)].filter(Boolean).join(' · ')}
                        </p>
                    </div>

                    {/* The three figures. */}
                    <div className="grid grid-cols-3 overflow-hidden rounded-xl border border-gray-200 bg-white text-center dark:border-white/10 dark:bg-gray-900">
                        <Figure label="Counted" value={qty(row.counted)} />
                        <Figure label="Books said" value={qty(row.books)} border />
                        <Figure label="Gap" value={gap(row.gap)} tone={gapTone(row.gap)} sub={row.value !== null && Number(row.value) !== 0 ? naira(row.value, { sign: true }) : null} />
                    </div>

                    {(row.breakdown || row.damaged > 0 || row.expired > 0) && (
                        <p className="text-sm text-gray-600 dark:text-gray-300">
                            {[row.breakdown && `Counted as ${row.breakdown}`, row.damaged > 0 && `${qty(row.damaged)} damaged`, row.expired > 0 && `${qty(row.expired)} expired (written off on approval)`].filter(Boolean).join(' · ')}
                        </p>
                    )}

                    {row.flags.length > 0 && (
                        <div className="flex flex-wrap gap-1.5">
                            {row.flags.map((f) => (
                                <span key={f} className={`rounded-md px-2 py-0.5 text-xs font-medium ${f.startsWith('Late') || f === 'Recount needed' ? 'bg-red-50 text-red-700 dark:bg-red-500/10 dark:text-red-300' : 'bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-300'}`}>{f}</span>
                            ))}
                        </div>
                    )}

                    {row.pair && (
                        <div className="rounded-xl border border-sky-200 bg-sky-50 p-3 text-sm dark:border-sky-500/20 dark:bg-sky-500/10">
                            <p className="font-semibold text-sky-900 dark:text-sky-200">{row.pair.label}{row.pair.counter ? ` by ${row.pair.counter}` : ''}</p>
                            <p className="mt-0.5 text-sky-800 dark:text-sky-300">
                                Counted {qty(row.pair.counted)} · books {qty(row.pair.books)} · gap <span className="font-semibold">{gap(row.pair.gap)}</span>
                                {row.pair.value !== null && Number(row.pair.value) !== 0 ? ` (${naira(row.pair.value, { sign: true })})` : ''}
                            </p>
                            <p className="mt-1 text-xs text-sky-700 dark:text-sky-400">Approving one of the two rejects the other.</p>
                        </div>
                    )}

                    {/* What happened: the story, loaded when the row is opened. */}
                    <section aria-label="What happened">
                        <h3 className="mb-2 text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">What happened</h3>
                        {story === undefined ? (
                            <div className="space-y-2" role="status" aria-label="Loading what happened">
                                <div className="stm-shimmer h-16 w-full" />
                                <div className="stm-shimmer h-3 w-2/3" />
                                <div className="stm-shimmer h-3 w-1/2" />
                                <div className="stm-shimmer h-3 w-3/5" />
                            </div>
                        ) : story === null ? (
                            <p className="text-sm text-gray-500">Could not load it. Pick the row again to retry.</p>
                        ) : (
                            <div className="text-gray-700 dark:text-gray-300" dangerouslySetInnerHTML={{ __html: story }} />
                        )}
                    </section>
                </div>
            </div>

            {/* The decision. */}
            <div className="shrink-0 border-t border-gray-200 bg-white p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:px-6 dark:border-white/10 dark:bg-gray-900">
                {row.canDecide ? (
                    <>
                        {row.needsNote && (
                            <textarea value={note} onChange={(e) => setNote(e.target.value)} rows={2}
                                placeholder="You counted this yourself. Say why you are deciding it."
                                className="mb-2 w-full rounded-lg border border-amber-300 bg-amber-50 p-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-white" />
                        )}
                        <div className="grid grid-cols-3 gap-2">
                            <button type="button" disabled={busy || noteMissing} onClick={() => onApprove(note)}
                                className="inline-flex items-center justify-center gap-1.5 rounded-xl bg-emerald-600 px-3 py-3 text-sm font-bold text-white shadow-sm hover:bg-emerald-700 disabled:opacity-50 sm:text-base">
                                <Icon name="check" className="h-5 w-5" strokeWidth={2.4} /> Approve
                            </button>
                            <button type="button" disabled={busy || noteMissing} onClick={() => onReject(note)}
                                className="inline-flex items-center justify-center gap-1.5 rounded-xl border border-gray-300 bg-white px-3 py-3 text-sm font-bold text-gray-800 hover:bg-gray-50 disabled:opacity-50 sm:text-base dark:border-white/15 dark:bg-gray-800 dark:text-gray-100">
                                <Icon name="x" className="h-5 w-5" strokeWidth={2.4} /> Reject
                            </button>
                            <button type="button" disabled={busy || !row.canRecount} onClick={onRecount}
                                className="inline-flex items-center justify-center gap-1.5 rounded-xl border border-amber-300 bg-amber-50 px-3 py-3 text-sm font-bold text-amber-800 hover:bg-amber-100 disabled:opacity-50 sm:text-base dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
                                <Icon name="recount" className="h-5 w-5" /> Recount
                            </button>
                        </div>
                        <p className="mt-2 hidden text-center text-xs text-gray-400 md:block">
                            <Key>A</Key> approve · <Key>R</Key> reject · <Key>C</Key> recount · <Key>↑</Key><Key>↓</Key> move · <Key>X</Key> tick
                        </p>
                    </>
                ) : (
                    <p className="py-2 text-center text-sm text-gray-600 dark:text-gray-300">{reason}</p>
                )}
                {row.recheck && (
                    <button type="button" disabled={busy} onClick={onRecheck}
                        className="mt-2 w-full rounded-xl bg-red-600 px-3 py-2.5 text-sm font-bold text-white hover:bg-red-700 disabled:opacity-50">
                        Re-check: post the late till sale
                    </button>
                )}
            </div>
        </div>
    );
}

function Figure({ label, value, tone = 'text-gray-950 dark:text-white', sub = null, border = false }) {
    return (
        <div className={`px-2 py-3 ${border ? 'border-x border-gray-200 dark:border-white/10' : ''}`}>
            <p className="text-xs font-medium text-gray-500 dark:text-gray-400">{label}</p>
            <p className={`text-2xl font-bold tabular-nums sm:text-3xl ${tone}`}>{value}</p>
            {sub && <p className={`text-xs font-semibold tabular-nums ${tone}`}>{sub}</p>}
        </div>
    );
}

function Key({ children }) {
    return <kbd className="mx-0.5 rounded border border-gray-300 bg-gray-50 px-1 font-sans text-[11px] text-gray-600 dark:border-white/15 dark:bg-white/5 dark:text-gray-300">{children}</kbd>;
}

/** Why there are no buttons, said plainly. */
function whyNot(row) {
    if (row.status === 'approved') return `Approved${row.approver ? ` by ${row.approver}` : ''}${row.ownCount ? ' (approved own count)' : ''} — stock corrected.`;
    if (row.status === 'rejected') return `Rejected${row.approver ? ` by ${row.approver}` : ''} — stock left as it was.`;
    if (row.status === 'sent_to_recount') return 'Being recounted. It can be decided once the recount is handed in.';
    if (row.whyNot) return row.whyNot;
    if (row.countedByMe) return 'You counted this, so someone else decides it.';
    return 'You cannot decide this one.';
}
