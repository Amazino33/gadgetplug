import { useCallback, useEffect, useMemo, useState } from 'react';
import api, { errorMessage } from '../lib/api';
import { ago, qty, today, when } from '../lib/format';
import { ConfirmDialog, Modal } from './Dialogs';
import Icon from './Icon';
import VirtualList from './VirtualList';

const STATUS = {
    assigned: ['Not started', 'bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-300'],
    in_progress: ['Counting', 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300'],
    submitted: ['Handed in', 'bg-sky-100 text-sky-800 dark:bg-sky-500/15 dark:text-sky-300'],
    approved: ['Approved', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300'],
    partially_approved: ['Partly approved', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300'],
    cancelled: ['Cancelled', 'bg-gray-100 text-gray-500 dark:bg-white/10 dark:text-gray-400'],
};

const TYPE = { count: 'Count', recount: 'Recount', mapping: 'Mapping' };

/**
 * Who is counting what: every task with its state, and the buttons to give
 * out a new one, add a counter there and then, or send a spot-check.
 */
export default function TasksView({ data, isOpen, act, preset, onPresetUsed }) {
    const [dialog, setDialog] = useState(null);

    // "Count these" from Not counted opens the new task with their aisles ticked.
    useEffect(() => {
        if (preset && data) { setDialog({ kind: 'assign', aisleIds: preset.aisleIds, quick: preset.quick }); onPresetUsed(); }
    }, [preset, data, onPresetUsed]);

    if (!data) return <ListSkeleton />;

    const open = data.tasks.filter((t) => t.isOpen);
    const done = data.tasks.filter((t) => !t.isOpen);

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            {isOpen && (
                <div className="flex shrink-0 flex-wrap items-center gap-2 border-b border-gray-200 bg-white px-3 py-2.5 sm:px-5 dark:border-white/10 dark:bg-gray-900">
                    <button type="button" onClick={() => setDialog({ kind: 'assign' })}
                        className="inline-flex items-center gap-1.5 rounded-xl bg-teal-600 px-4 py-2.5 text-sm font-bold text-white shadow-sm hover:bg-teal-700">
                        <span className="text-lg leading-none">+</span> New count task
                    </button>
                    {data.spotCheck > 0 && (
                        <button type="button" onClick={() => setDialog({ kind: 'spot' })}
                            className="rounded-xl border border-gray-300 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-white/15 dark:bg-gray-800 dark:text-gray-200">
                            Spot-check ({data.spotCheck} looked fine)
                        </button>
                    )}
                    {data.canCounters && (
                        <a href={data.countersUrl} className="ml-auto inline-flex items-center gap-1 text-sm font-medium text-teal-700 hover:underline dark:text-teal-300">
                            Counters & sign-in QR <Icon name="external" className="h-4 w-4" />
                        </a>
                    )}
                </div>
            )}

            <div className="min-h-0 flex-1 overflow-y-auto">
                <div className="mx-auto max-w-4xl space-y-6 p-3 sm:p-5">
                    {data.tasks.length === 0 && (
                        <div className="rounded-2xl border border-dashed border-gray-300 p-8 text-center dark:border-white/15">
                            <p className="text-base font-semibold text-gray-900 dark:text-white">No tasks yet</p>
                            <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">Give someone aisles to count, or a Quick count (no aisles needed).</p>
                            {isOpen && (
                                <button type="button" onClick={() => setDialog({ kind: 'assign' })} className="mt-4 rounded-xl bg-teal-600 px-4 py-2.5 text-sm font-bold text-white hover:bg-teal-700">New count task</button>
                            )}
                        </div>
                    )}

                    {open.length > 0 && <TaskGroup title={`Out with counters (${open.length})`} tasks={open} onSee={(t) => setDialog({ kind: 'entries', task: t })} onCancel={(t) => setDialog({ kind: 'cancel', task: t })} onRelease={(t) => setDialog({ kind: 'release', task: t })} />}
                    {done.length > 0 && <TaskGroup title="Done" tasks={done} onSee={(t) => setDialog({ kind: 'entries', task: t })} />}
                </div>
            </div>

            {dialog?.kind === 'assign' && (
                <AssignDialog data={data} initialAisles={dialog.aisleIds ?? []} initialQuick={dialog.quick ?? false} act={act} onClose={() => setDialog(null)} />
            )}
            {dialog?.kind === 'entries' && <TaskEntriesDialog task={dialog.task} onClose={() => setDialog(null)} />}
            {dialog?.kind === 'spot' && <SpotCheckDialog data={data} act={act} onClose={() => setDialog(null)} />}
            {dialog?.kind === 'cancel' && (
                <ConfirmDialog title={`Cancel ${dialog.task.assignee ?? 'this'}'s task?`} confirmLabel="Cancel the task" tone="gray"
                    body="Its aisles become free for another task. Anything already counted on it stays on record but does not count as counted."
                    onClose={() => setDialog(null)}
                    onConfirm={() => { const t = dialog.task; setDialog(null); act(() => api.post(`/tasks/${t.id}/cancel`)); }} />
            )}
            {dialog?.kind === 'release' && (
                <ConfirmDialog title="Let another phone carry on?" confirmLabel="Release the phone" tone="gray"
                    body={dialog.task.phone?.pending > 0
                        ? `When last seen, ${dialog.task.phone.label} still had ${dialog.task.phone.pending} count(s) not uploaded. If it can get signal, open the task on it first: they upload by themselves. Released now, they are lost.`
                        : 'Everything counted on that phone has reached the server. The next phone to open the task carries on from there.'}
                    onClose={() => setDialog(null)}
                    onConfirm={() => { const t = dialog.task; setDialog(null); act(() => api.post(`/tasks/${t.id}/release`, { accept_loss: true })); }} />
            )}
        </div>
    );
}

function TaskGroup({ title, tasks, onSee, onCancel, onRelease }) {
    return (
        <section>
            <h2 className="mb-2 text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{title}</h2>
            <ul className="divide-y divide-gray-100 overflow-hidden rounded-2xl border border-gray-200 bg-white dark:divide-white/5 dark:border-white/10 dark:bg-gray-900">
                {tasks.map((t) => (
                    <li key={t.id} className="flex flex-wrap items-center gap-3 px-4 py-3">
                        <div className="min-w-0 flex-1">
                            <p className="flex flex-wrap items-center gap-2">
                                <span className="font-semibold text-gray-950 dark:text-white">{t.assignee ?? 'Unassigned'}</span>
                                <span className={`rounded px-1.5 py-px text-[11px] font-semibold ${t.type === 'recount' ? 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300' : 'bg-gray-100 text-gray-600 dark:bg-white/10 dark:text-gray-300'}`}>{TYPE[t.type] ?? t.type}</span>
                                <span className={`rounded px-1.5 py-px text-[11px] font-semibold ${STATUS[t.status]?.[1] ?? ''}`}>{STATUS[t.status]?.[0] ?? t.status}</span>
                                {t.overdue && <span className="rounded bg-red-600 px-1.5 py-px text-[11px] font-semibold text-white">Overdue</span>}
                            </p>
                            <p className="mt-0.5 text-sm text-gray-600 dark:text-gray-300">{t.covers}</p>
                            {t.status !== 'cancelled' && <Progress t={t} onSee={onSee} />}
                            <p className="text-xs text-gray-500 dark:text-gray-400">
                                {[t.dueDate && `Due ${new Date(t.dueDate + 'T12:00:00').toLocaleDateString('en-NG', { weekday: 'short', day: 'numeric', month: 'short' })}`,
                                    t.submittedAt && `Handed in ${when(t.submittedAt)}`,
                                    t.phone && `${t.phone.label}${t.phone.seen ? `, seen ${t.phone.seen}` : ''}`]
                                    .filter(Boolean).join(' · ')}
                            </p>
                        </div>
                        {t.isOpen && (onRelease || onCancel) && (
                            <div className="flex shrink-0 gap-2">
                                {t.phone && onRelease && (
                                    <button type="button" onClick={() => onRelease(t)} className="rounded-lg border border-amber-300 px-3 py-1.5 text-sm font-semibold text-amber-800 hover:bg-amber-50 dark:border-amber-500/30 dark:text-amber-200 dark:hover:bg-amber-500/10">Release phone</button>
                                )}
                                {onCancel && (
                                    <button type="button" onClick={() => onCancel(t)} className="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-white/15 dark:text-gray-200 dark:hover:bg-white/5">Cancel</button>
                                )}
                            </div>
                        )}
                    </li>
                ))}
            </ul>
        </section>
    );
}

/**
 * How far a counter has got: the phone sends each count up as it is saved,
 * so this moves while they count, long before they hand the task in.
 */
function Progress({ t, onSee }) {
    const waiting = t.isOpen && t.phone?.pending > 0;

    if (t.recorded === 0 && !waiting) {
        return t.isOpen ? <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">Nothing recorded yet</p> : null;
    }

    return (
        <p className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
            <button type="button" onClick={() => onSee(t)} disabled={t.recorded === 0}
                className="inline-flex items-center gap-1 rounded-lg bg-teal-50 px-2 py-1 font-semibold text-teal-800 hover:bg-teal-100 disabled:cursor-default disabled:hover:bg-teal-50 dark:bg-teal-500/10 dark:text-teal-200 dark:hover:bg-teal-500/20">
                <span className="tabular-nums">{qty(t.recorded)}{t.toCount ? ` of ${qty(t.toCount)}` : ''}</span>
                <span>{t.recorded === 1 ? 'product' : 'products'} recorded{t.isOpen ? ' so far' : ''}</span>
                {t.recorded > 0 && <Icon name="chevronRight" className="h-4 w-4" />}
            </button>
            {t.isOpen && t.lastAt && <span className="text-gray-500 dark:text-gray-400">last one {ago(t.lastAt)}</span>}
            {waiting && <span className="rounded bg-amber-100 px-1.5 py-0.5 text-xs font-semibold text-amber-800 dark:bg-amber-500/15 dark:text-amber-300">+{qty(t.phone.pending)} still on the phone</span>}
        </p>
    );
}

const ENTRY_ROW = 64;

/** Everything a task has recorded so far, newest first, with a search. */
function TaskEntriesDialog({ task, onClose }) {
    const [data, setData] = useState(null);
    const [error, setError] = useState(null);
    const [search, setSearch] = useState('');
    const [loading, setLoading] = useState(false);

    const load = useCallback(() => {
        setLoading(true);
        api.get(`/tasks/${task.id}/entries`)
            .then(({ data: d }) => { setData(d); setError(null); })
            .catch((e) => setError(errorMessage(e)))
            .finally(() => setLoading(false));
    }, [task.id]);

    useEffect(() => { load(); }, [load]);

    const shown = useMemo(() => {
        if (!data) return [];
        const words = search.trim().toLowerCase().split(/\s+/).filter(Boolean);
        if (words.length === 0) return data.entries;
        return data.entries.filter((e) => {
            const hay = [e.product, e.sku, e.aisle].filter(Boolean).join(' ').toLowerCase();
            return words.every((w) => hay.includes(w));
        });
    }, [data, search]);

    const products = data ? new Set(data.entries.map((e) => e.productId)).size : 0;

    return (
        <Modal title={`${task.assignee ?? 'This task'}: recorded so far`} onClose={onClose} wide>
            <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {data
                    ? `${qty(products)} ${products === 1 ? 'product' : 'products'}${data.entries.length !== products ? ` (${qty(data.entries.length)} counts: some were found on more than one aisle)` : ''}${task.isOpen ? '. Not handed in yet, so they can still change these.' : '.'}`
                    : 'Loading what has been counted…'}
            </p>
            {data?.pending > 0 && task.isOpen && (
                <p className="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-500/10 dark:text-amber-200">
                    {qty(data.pending)} more {data.pending === 1 ? 'count is' : 'counts are'} still on the phone, waiting for signal. They show here once uploaded.
                </p>
            )}

            <div className="mt-3 flex items-center gap-2">
                <div className="relative flex-1">
                    <Icon name="search" className="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
                    <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Find a product, SKU or aisle"
                        className="w-full rounded-lg border border-gray-200 bg-white py-2 pl-8 pr-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 dark:border-white/10 dark:bg-gray-950 dark:text-white" />
                </div>
                <button type="button" onClick={load} disabled={loading} title="Check again" aria-label="Check again"
                    className="rounded-lg border border-gray-300 p-2 text-gray-600 hover:bg-gray-50 disabled:opacity-50 dark:border-white/15 dark:text-gray-300 dark:hover:bg-white/5">
                    <Icon name="refresh" className={`h-4 w-4 ${loading ? 'animate-spin' : ''}`} />
                </button>
            </div>

            <div className="mt-2 flex flex-col overflow-hidden rounded-xl border border-gray-200 dark:border-white/10"
                style={{ height: `min(55vh, ${Math.max(3, shown.length) * ENTRY_ROW + 2}px)` }}>
                {error ? (
                    <p className="p-6 text-center text-sm text-red-600 dark:text-red-400">{error}</p>
                ) : !data ? (
                    <div className="space-y-2 p-3">{[0, 1, 2].map((i) => <div key={i} className="stm-shimmer h-10 rounded-lg" />)}</div>
                ) : (
                    <VirtualList items={shown} rowHeight={ENTRY_ROW} label="Recorded so far"
                        empty={<li className="px-6 py-10 text-center text-sm text-gray-500 dark:text-gray-400">{search ? 'Nothing matches that.' : 'Nothing has reached the server yet.'}</li>}
                        renderRow={(e) => (
                            <li key={e.id} style={{ height: ENTRY_ROW }} className="flex items-center gap-3 border-b border-gray-100 px-3 dark:border-white/5">
                                <div className="min-w-0 flex-1">
                                    <p className="truncate font-semibold text-gray-950 dark:text-white">{e.product}</p>
                                    <p className="truncate text-xs text-gray-500 dark:text-gray-400">
                                        {[e.aisle, e.breakdown, e.damaged > 0 && `${qty(e.damaged)} damaged`, e.expired > 0 && `${qty(e.expired)} expired`, when(e.countedAt)].filter(Boolean).join(' · ')}
                                    </p>
                                </div>
                                <p className="shrink-0 text-right">
                                    <span className="block text-base font-bold tabular-nums text-gray-950 dark:text-white">{e.notOnShelf ? '0' : qty(e.counted)}</span>
                                    <span className="block text-[11px] text-gray-500 dark:text-gray-400">{e.notOnShelf ? 'not on shelf' : e.unit}</span>
                                </p>
                            </li>
                        )} />
                )}
            </div>
            <p className="mt-2 text-xs text-gray-500 dark:text-gray-400">Shortages and overs show on To decide once the task is handed in.</p>
        </Modal>
    );
}

/** A new count task: aisles (or a Quick count), who, and when. */
function AssignDialog({ data, initialAisles, initialQuick, act, onClose }) {
    const [quick, setQuick] = useState(initialQuick);
    const [picked, setPicked] = useState(() => new Set(initialAisles.filter((id) => data.aisles.some((a) => a.id === id && !a.heldBy))));
    const [filter, setFilter] = useState('');
    const [who, setWho] = useState('');
    const [due, setDue] = useState(today());
    const [people, setPeople] = useState(data.people);
    const [warnings, setWarnings] = useState([]);
    const [adding, setAdding] = useState(false);
    const [newName, setNewName] = useState('');
    const [made, setMade] = useState(null);
    const [error, setError] = useState(null);
    const [sending, setSending] = useState(false);

    const shown = useMemo(() => {
        const f = filter.trim().toLowerCase();
        return f ? data.aisles.filter((a) => a.label.toLowerCase().includes(f)) : data.aisles;
    }, [filter, data.aisles]);

    // The same-day warning, as aisles are ticked.
    useEffect(() => {
        if (quick || picked.size === 0) { setWarnings([]); return undefined; }
        const t = setTimeout(() => {
            api.post('/tasks/warnings', { aisle_ids: [...picked] }).then(({ data: d }) => setWarnings(d.warnings)).catch(() => {});
        }, 300);
        return () => clearTimeout(t);
    }, [picked, quick]);

    const freeWarned = [...new Set(warnings.flatMap((w) => w.elsewhere.filter((a) => !a.held_by).map((a) => a.id)))].filter((id) => !picked.has(id));

    const addCounter = async () => {
        setError(null);
        try {
            const { data: d } = await api.post('/counters', { name: newName });
            setPeople(d.people);
            setWho(String(d.person.id));
            setMade(d);
            setAdding(false);
            setNewName('');
        } catch (e) {
            setError(errorMessage(e));
        }
    };

    const send = async () => {
        setSending(true);
        const ok = await act(() => api.post('/tasks', { quick, aisle_ids: [...picked], assigned_to: Number(who), due_date: due }));
        setSending(false);
        if (ok) onClose();
    };

    const toggle = (id) => setPicked((s) => { const n = new Set(s); n.has(id) ? n.delete(id) : n.add(id); return n; });

    return (
        <Modal title="New count task" wide onClose={onClose}>
            <label className="mt-4 flex cursor-pointer items-start gap-3 rounded-xl border border-gray-200 p-3 dark:border-white/10">
                <input type="checkbox" checked={quick} onChange={(e) => setQuick(e.target.checked)} className="mt-0.5 h-5 w-5 rounded border-gray-300 text-teal-600 focus:ring-teal-500" />
                <span>
                    <span className="block font-semibold text-gray-900 dark:text-white">Quick count: no aisles needed</span>
                    <span className="block text-sm text-gray-500 dark:text-gray-400">The phone asks which aisle they are in and maps what they count to it. Good for a first count.</span>
                </span>
            </label>

            {!quick && (
                <div className="mt-4">
                    <div className="flex items-center justify-between gap-2">
                        <span className="text-sm font-medium text-gray-700 dark:text-gray-200">Aisles {picked.size > 0 && <span className="text-teal-700 dark:text-teal-300">· {picked.size} ticked</span>}</span>
                        <input type="search" value={filter} onChange={(e) => setFilter(e.target.value)} placeholder="Find an aisle"
                            className="w-40 rounded-lg border border-gray-200 px-2 py-1 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 dark:border-white/10 dark:bg-gray-950 dark:text-white" />
                    </div>
                    {data.aisles.length === 0 ? (
                        <p className="mt-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-200">No aisles set up at this branch. Use a Quick count.</p>
                    ) : (
                        <ul className="mt-2 grid max-h-56 grid-cols-1 gap-1 overflow-y-auto rounded-xl border border-gray-200 p-1.5 sm:grid-cols-2 dark:border-white/10">
                            {shown.map((a) => (
                                <li key={a.id}>
                                    <label className={`flex items-center gap-2 rounded-lg px-2 py-1.5 text-sm ${a.heldBy ? 'opacity-50' : 'cursor-pointer hover:bg-gray-50 dark:hover:bg-white/5'}`}>
                                        <input type="checkbox" disabled={!!a.heldBy} checked={picked.has(a.id)} onChange={() => toggle(a.id)} className="h-4 w-4 rounded border-gray-300 text-teal-600 focus:ring-teal-500" />
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate font-medium text-gray-900 dark:text-white">{a.label}</span>
                                            <span className="block text-xs text-gray-500 dark:text-gray-400">{a.heldBy ? `In ${a.heldBy}'s task` : `${a.products} products`}</span>
                                        </span>
                                    </label>
                                </li>
                            ))}
                        </ul>
                    )}
                    {warnings.length > 0 && (
                        <div className="mt-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-100">
                            <p className="font-semibold">Some of these products are also in other aisles</p>
                            <p className="mt-0.5">Count every place a product sits on the same day, so nothing moved between them is counted twice or missed.</p>
                            <ul className="mt-1.5 list-disc space-y-0.5 pl-5">
                                {warnings.slice(0, 6).map((w) => (
                                    <li key={w.product_id}><strong>{w.product}</strong> is also in {w.elsewhere.map((a) => a.label + (a.held_by ? ` (in ${a.held_by}'s task)` : '')).join(', ')}</li>
                                ))}
                                {warnings.length > 6 && <li>and {warnings.length - 6} more</li>}
                            </ul>
                            {freeWarned.length > 0 && (
                                <button type="button" onClick={() => setPicked((s) => new Set([...s, ...freeWarned]))} className="mt-2 rounded-lg bg-amber-500 px-3 py-1.5 font-semibold text-white hover:bg-amber-600">Add these aisles to this task</button>
                            )}
                        </div>
                    )}
                </div>
            )}

            <div className="mt-4 grid gap-3 sm:grid-cols-2">
                <label className="block">
                    <span className="text-sm font-medium text-gray-700 dark:text-gray-200">Who counts</span>
                    <select value={who} onChange={(e) => setWho(e.target.value)}
                        className="mt-1 w-full rounded-lg border border-gray-300 bg-white p-2.5 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 dark:border-white/15 dark:bg-gray-950 dark:text-white">
                        <option value="">Choose a person</option>
                        {people.map((p) => <option key={p.id} value={p.id}>{p.name}{p.isCounter ? ' (counter)' : ''}</option>)}
                    </select>
                </label>
                <label className="block">
                    <span className="text-sm font-medium text-gray-700 dark:text-gray-200">Due</span>
                    <input type="date" value={due} min={today()} onChange={(e) => setDue(e.target.value)}
                        className="mt-1 w-full rounded-lg border border-gray-300 bg-white p-2.5 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 dark:border-white/15 dark:bg-gray-950 dark:text-white" />
                </label>
            </div>

            {data.canCounters && !adding && !made && (
                <button type="button" onClick={() => setAdding(true)} className="mt-2 text-sm font-semibold text-teal-700 hover:underline dark:text-teal-300">+ Add a counter (someone with no account)</button>
            )}
            {adding && (
                <div className="mt-2 flex gap-2">
                    <input value={newName} onChange={(e) => setNewName(e.target.value)} placeholder="Their name, e.g. Ngozi Eze" autoFocus
                        className="flex-1 rounded-lg border border-gray-300 p-2.5 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 dark:border-white/15 dark:bg-gray-950 dark:text-white" />
                    <button type="button" disabled={newName.trim() === ''} onClick={addCounter} className="rounded-lg bg-gray-900 px-3 text-sm font-semibold text-white disabled:opacity-50 dark:bg-white dark:text-gray-900">Add</button>
                </div>
            )}
            {made && (
                <div className="mt-3 rounded-xl border border-teal-200 bg-teal-50 p-3 text-sm dark:border-teal-500/20 dark:bg-teal-500/10">
                    <p className="font-semibold text-teal-900 dark:text-teal-100">{made.person.name} can count now</p>
                    <p className="mt-1 text-teal-800 dark:text-teal-200">Their code: <span className="font-mono text-lg font-bold tracking-widest">{made.code}</span> (shown once — write it down)</p>
                    <p className="mt-1 break-all text-teal-800 dark:text-teal-200">They sign in at <a className="underline" href={made.joinUrl} target="_blank" rel="noreferrer">{made.joinUrl}</a>, or scan the branch's QR (Counters screen → Sign-in QR codes).</p>
                </div>
            )}

            {error && <p className="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-700 dark:bg-red-500/10 dark:text-red-300">{error}</p>}

            <div className="mt-5 flex gap-2">
                <button type="button" onClick={onClose} className="flex-1 rounded-xl border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-white/15 dark:text-gray-200 dark:hover:bg-white/5">Cancel</button>
                <button type="button" disabled={sending || !who || (!quick && picked.size === 0)} onClick={send}
                    className="flex-1 rounded-xl bg-teal-600 px-4 py-2.5 text-sm font-bold text-white hover:bg-teal-700 disabled:opacity-50">
                    {quick ? 'Give the Quick count' : `Give ${picked.size || ''} aisle${picked.size === 1 ? '' : 's'}`}
                </button>
            </div>
        </Modal>
    );
}

function SpotCheckDialog({ data, act, onClose }) {
    const [who, setWho] = useState('');
    const [percent, setPercent] = useState(data.spotDefault);
    const [due, setDue] = useState(today());

    return (
        <Modal title="Spot-check counts that looked fine" onClose={onClose}>
            <p className="mt-2 text-sm text-gray-600 dark:text-gray-300">
                {data.spotCheck} counts looked fine and are waiting. A random share is counted again, blind, by someone who did not count them. Counter accuracy shows how the first counts held up.
            </p>
            <div className="mt-4 grid gap-3 sm:grid-cols-3">
                <label className="block sm:col-span-3">
                    <span className="text-sm font-medium text-gray-700 dark:text-gray-200">Who checks</span>
                    <select value={who} onChange={(e) => setWho(e.target.value)} className="mt-1 w-full rounded-lg border border-gray-300 bg-white p-2.5 text-sm dark:border-white/15 dark:bg-gray-950 dark:text-white">
                        <option value="">Choose a person</option>
                        {data.people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                    </select>
                </label>
                <label className="block">
                    <span className="text-sm font-medium text-gray-700 dark:text-gray-200">Share (%)</span>
                    <input type="number" min={1} max={100} value={percent} onChange={(e) => setPercent(e.target.value)} className="mt-1 w-full rounded-lg border border-gray-300 p-2.5 text-sm dark:border-white/15 dark:bg-gray-950 dark:text-white" />
                </label>
                <label className="block sm:col-span-2">
                    <span className="text-sm font-medium text-gray-700 dark:text-gray-200">Due</span>
                    <input type="date" value={due} min={today()} onChange={(e) => setDue(e.target.value)} className="mt-1 w-full rounded-lg border border-gray-300 p-2.5 text-sm dark:border-white/15 dark:bg-gray-950 dark:text-white" />
                </label>
            </div>
            <div className="mt-5 flex gap-2">
                <button type="button" onClick={onClose} className="flex-1 rounded-xl border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 dark:border-white/15 dark:text-gray-200">Cancel</button>
                <button type="button" disabled={!who} onClick={async () => { if (await act(() => api.post('/spot-check', { assigned_to: Number(who), percent: Number(percent), due_date: due }))) onClose(); }}
                    className="flex-1 rounded-xl bg-teal-600 px-4 py-2.5 text-sm font-bold text-white hover:bg-teal-700 disabled:opacity-50">Send the spot-check</button>
            </div>
        </Modal>
    );
}

export function ListSkeleton() {
    return (
        <div className="space-y-2 p-4" role="status" aria-label="Loading">
            {Array.from({ length: 6 }).map((_, i) => <div key={i} className="stm-shimmer h-14 w-full" />)}
        </div>
    );
}
