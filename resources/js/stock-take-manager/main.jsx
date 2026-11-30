import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import api, { CONFIG, errorMessage } from './lib/api';
import { SECTIONS, TABS, isSection, tabByKey, visibleRows } from './lib/tabs';
import { qty } from './lib/format';
import TopBar from './components/TopBar';
import ResultList from './components/ResultList';
import Detail from './components/Detail';
import Icon from './components/Icon';
import { ConfirmDialog, Modal, RecountDialog, Toasts } from './components/Dialogs';
import TasksView from './components/TasksView';
import NotCountedView from './components/NotCountedView';
import UnknownView from './components/UnknownView';
import '../../css/stock-take-manager.css';

/**
 * The Stock Take app for managers: results and approval on one screen.
 *
 * One request loads everything; after that, moving through the list is
 * instant and each decision sends back only what it changed. On a laptop the
 * list sits beside the chosen count (and its story); on a phone the list and
 * one count at a time, with the buttons under the thumb. After a decision it
 * moves on to the next count by itself.
 */

function useWide() {
    const query = '(min-width: 768px)';
    const [wide, setWide] = useState(() => window.matchMedia(query).matches);
    useEffect(() => {
        const m = window.matchMedia(query);
        const on = () => setWide(m.matches);
        m.addEventListener('change', on);
        return () => m.removeEventListener('change', on);
    }, []);
    return wide;
}

function typing(e) {
    const t = e.target;
    return t instanceof HTMLElement && (t.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName));
}

function App() {
    const wide = useWide();
    const [overview, setOverview] = useState(null);
    const [rows, setRows] = useState(null);
    const [error, setError] = useState(null);
    const [refreshing, setRefreshing] = useState(false);
    const [tab, setTab] = useState(() => new URLSearchParams(location.search).get('list') || 'decide');
    const [search, setSearch] = useState('');
    const [selectedId, setSelectedId] = useState(null);
    const [phoneDetail, setPhoneDetail] = useState(false);
    const [ticked, setTicked] = useState(() => new Set());
    const [busy, setBusy] = useState(false);
    const [stories, setStories] = useState(() => new Map());
    const [dialog, setDialog] = useState(null);
    const [toasts, setToasts] = useState([]);
    const [tasks, setTasks] = useState(null);
    const [notCounted, setNotCounted] = useState(null);
    const [unknown, setUnknown] = useState(null);
    const [preset, setPreset] = useState(null);
    const loadingStories = useRef(new Set());
    const chosenTab = useRef(new URLSearchParams(location.search).get('list'));

    const toast = useCallback((t) => {
        const id = Math.random().toString(36).slice(2);
        setToasts((all) => [...all.slice(-2), { id, ...t }]);
        setTimeout(() => setToasts((all) => all.filter((x) => x.id !== id)), t.ok === false ? 7000 : 3500);
    }, []);

    const load = useCallback(async (quiet = false) => {
        if (quiet) setRefreshing(true);
        try {
            const { data } = await api.get('/board');
            setOverview(data.overview);
            setRows(data.rows);
            setStories(new Map());
            setError(null);
            if (!quiet && !chosenTab.current && data.rows.length === 0 && data.overview.isOpen) setTab('tasks');
            if (quiet) { setTasks(null); setNotCounted(null); setUnknown(null); }
        } catch (e) {
            if (quiet) toast({ ok: false, message: errorMessage(e) });
            else setError(errorMessage(e));
        } finally {
            setRefreshing(false);
        }
    }, [toast]);

    useEffect(() => { load(); }, [load]);

    useEffect(() => {
        if (tab === 'tasks') api.get('/tasks').then(({ data }) => setTasks(data)).catch((e) => toast({ ok: false, message: errorMessage(e) }));
        if (tab === 'notCounted') api.get('/not-counted').then(({ data }) => setNotCounted(data.products)).catch((e) => toast({ ok: false, message: errorMessage(e) }));
        if (tab === 'unknown') api.get('/unknown').then(({ data }) => setUnknown(data.items)).catch((e) => toast({ ok: false, message: errorMessage(e) }));
    }, [tab, toast]);

    // While Tasks is on screen, how far each counter has got is checked
    // again every 30 seconds (quietly: a failed check just waits for the next).
    useEffect(() => {
        if (tab !== 'tasks') return undefined;
        const timer = setInterval(() => {
            if (document.visibilityState !== 'visible') return;
            api.get('/tasks').then(({ data }) => setTasks(data)).catch(() => {});
        }, 30000);
        return () => clearInterval(timer);
    }, [tab]);

    // The list kept in the address, so a reload or a shared link opens on it.
    useEffect(() => {
        const url = new URL(location.href);
        url.searchParams.set('list', tab);
        history.replaceState(null, '', url);
    }, [tab]);

    const visible = useMemo(() => (rows ? visibleRows(rows, tab, search) : []), [rows, tab, search]);
    const counts = useMemo(() => Object.fromEntries(TABS.map((t) => [t.key, rows ? rows.filter(t.match).length : null])), [rows]);
    const selected = useMemo(() => visible.find((r) => r.id === selectedId) ?? null, [visible, selectedId]);
    const index = selected ? visible.indexOf(selected) : -1;
    const unflagged = useMemo(() => (rows ?? []).filter((r) => r.status === 'pending' && !r.needsRecount).length, [rows]);

    // On a laptop the first count is open from the start.
    useEffect(() => {
        if (wide && !selected && visible.length > 0) setSelectedId(visible[0].id);
    }, [wide, selected, visible]);

    // The story of the chosen count, and of the next (so it is there when wanted).
    const fetchStory = useCallback((id) => {
        if (!id || stories.has(id) || loadingStories.current.has(id)) return;
        loadingStories.current.add(id);
        api.get(`/results/${id}/story`)
            .then(({ data }) => setStories((m) => new Map(m).set(id, data.html)))
            .catch(() => setStories((m) => new Map(m).set(id, null)))
            .finally(() => loadingStories.current.delete(id));
    }, [stories]);

    // The next story only once this one has been looked at for a moment, and
    // never while a decision is on its way: on shared hosting that runs few
    // requests at a time, the app's own extras must not hold up a decision.
    useEffect(() => {
        if (!selected) return undefined;
        fetchStory(selected.id);
        if (busy) return undefined;
        const t = setTimeout(() => fetchStory(visible[index + 1]?.id), 1200);
        return () => clearTimeout(t);
    }, [selected, index, visible, fetchStory, busy]);

    const select = useCallback((id) => {
        setSelectedId(id);
        if (!wide) setPhoneDetail(true);
    }, [wide]);

    const move = useCallback((step) => {
        if (visible.length === 0) return;
        const next = index < 0 ? 0 : Math.max(0, Math.min(visible.length - 1, index + step));
        setSelectedId(visible[next].id);
    }, [visible, index]);

    /** Puts what came back in place, and moves on if the count left this list. */
    const apply = useCallback((data, { advanceFrom } = {}) => {
        const changed = new Map((data.rows ?? []).map((r) => [r.id, r]));
        const all = rows ?? [];
        const known = new Set(all.map((r) => r.id));
        const nextRows = [...all.map((r) => changed.get(r.id) ?? r), ...(data.rows ?? []).filter((r) => !known.has(r.id))];
        if (data.rows) setRows(nextRows);
        if (data.overview) setOverview(data.overview);
        if (data.tasks) setTasks(data);
        if (data.items) setUnknown(data.items);
        setStories((m) => { const n = new Map(m); changed.forEach((_, id) => n.delete(id)); return n; });
        setTicked(new Set());
        if (data.notice) toast(data.notice);

        if (advanceFrom !== undefined && data.rows) {
            const after = visibleRows(nextRows, tab, search);
            if (!after.some((r) => r.id === selectedId)) {
                const next = after[Math.min(advanceFrom, after.length - 1)];
                setSelectedId(next?.id ?? null);
                if (!next) setPhoneDetail(false);
            }
        }
    }, [rows, tab, search, selectedId, toast]);

    const act = useCallback(async (request, opts) => {
        setBusy(true);
        try {
            const { data } = await request();
            apply(data, opts);
            return true;
        } catch (e) {
            toast({ ok: false, message: errorMessage(e) });
            return false;
        } finally {
            setBusy(false);
        }
    }, [apply, toast]);

    const approve = useCallback((note) => selected?.canDecide && act(() => api.post(`/results/${selected.id}/approve`, { note: note || null }), { advanceFrom: index }), [selected, act, index]);
    const reject = useCallback((note) => selected?.canDecide && act(() => api.post(`/results/${selected.id}/reject`, { note: note || null }), { advanceFrom: index }), [selected, act, index]);
    const recheck = useCallback(() => selected && act(() => api.post(`/results/${selected.id}/recheck`)), [selected, act]);

    const openRecount = useCallback((ids) => setDialog({ kind: 'recount', ids }), []);

    const visibleIds = useMemo(() => new Set(visible.map((r) => r.id)), [visible]);
    const tickedIds = useMemo(() => [...ticked].filter((id) => visibleIds.has(id)), [ticked, visibleIds]);
    const toggleTick = useCallback((id) => setTicked((s) => { const n = new Set(s); n.has(id) ? n.delete(id) : n.add(id); return n; }), []);

    // Keyboard: move, decide and tick without the mouse.
    useEffect(() => {
        const onKey = (e) => {
            if (dialog || isSection(tab) || typing(e) || e.metaKey || e.ctrlKey || e.altKey) return;
            const k = e.key.toLowerCase();
            if (k === 'arrowdown' || k === 'j') { e.preventDefault(); move(1); }
            else if (k === 'arrowup' || k === 'k') { e.preventDefault(); move(-1); }
            else if (k === 'a' && selected?.canDecide && !selected.needsNote && !busy) { e.preventDefault(); approve(); }
            else if (k === 'r' && selected?.canDecide && !selected.needsNote && !busy) { e.preventDefault(); reject(); }
            else if (k === 'c' && selected?.canRecount && !busy) { e.preventDefault(); openRecount([selected.id]); }
            else if (k === 'x' && selected) { e.preventDefault(); setTicked((s) => { const n = new Set(s); n.has(selected.id) ? n.delete(selected.id) : n.add(selected.id); return n; }); }
            else if (k === 'escape') { setTicked(new Set()); }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [dialog, tab, move, selected, busy, approve, reject, openRecount]);

    if (error) {
        return (
            <div className="flex h-full flex-col items-center justify-center gap-3 p-6 text-center">
                <p className="text-lg font-semibold text-gray-900 dark:text-white">Could not open this stock take</p>
                <p className="text-sm text-gray-500">{error}</p>
                <button type="button" onClick={() => load()} className="rounded-xl bg-teal-600 px-4 py-2.5 text-sm font-bold text-white hover:bg-teal-700">Try again</button>
                <a href={CONFIG.classicUrl} className="text-sm text-teal-700 underline">Open the classic view</a>
            </div>
        );
    }

    const listPane = (
        <ResultList rows={visible} selectedId={selectedId} ticked={ticked} search={search} onSearch={setSearch}
            onSelect={select}
            onTick={toggleTick}
            onTickAll={(on) => setTicked(on ? new Set(visible.map((r) => r.id)) : new Set())}
            emptyText={rows === null ? '' : search ? 'Nothing matches that.' : rows.length === 0 ? (
                <span className="block space-y-3">
                    <span className="block text-base font-semibold text-gray-800 dark:text-gray-100">No counts handed in yet</span>
                    <span className="block">Counts appear here as counters hand their tasks in.</span>
                    <button type="button" onClick={() => setTab('tasks')} className="inline-block rounded-xl bg-teal-600 px-4 py-2.5 font-semibold text-white hover:bg-teal-700">Give out counting tasks</button>
                </span>
            ) : emptyFor(tab)} />
    );

    const detailPane = (
        <Detail row={selected} story={selected ? stories.get(selected.id) : undefined} busy={busy}
            position={selected ? `${index + 1} of ${visible.length} · ${tabByKey(tab).label}` : ''}
            onApprove={approve} onReject={reject} onRecheck={recheck}
            onRecount={() => selected && openRecount([selected.id])}
            onBack={() => setPhoneDetail(false)} onPrev={() => move(-1)} onNext={() => move(1)} />
    );

    return (
        <div className="flex h-full flex-col bg-gray-50 dark:bg-gray-950">
            <TopBar overview={overview} unflagged={unflagged} refreshing={refreshing} onRefresh={() => load(true)}
                onApproveUnflagged={() => setDialog({ kind: 'unflagged' })}
                onFinish={() => setDialog({ kind: 'finish' })}
                onCarryOver={() => setDialog({ kind: 'carry' })} />

            {/* The lists, with how many in each. */}
            <nav className={`flex shrink-0 gap-1 overflow-x-auto border-b border-gray-200 bg-white px-2 py-1.5 sm:px-4 dark:border-white/10 dark:bg-gray-900 ${!wide && phoneDetail ? 'hidden' : ''}`} aria-label="Lists">
                {TABS.map((t) => (
                    <button key={t.key} type="button" onClick={() => { setTab(t.key); setTicked(new Set()); setSelectedId(null); }}
                        className={`inline-flex shrink-0 items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-medium ${tab === t.key ? 'bg-teal-50 text-teal-800 ring-1 ring-teal-600/20 dark:bg-teal-500/15 dark:text-teal-200' : 'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/5'}`}>
                        {t.label}
                        {counts[t.key] > 0 && <Badge tone={t.tone} active={tab === t.key}>{qty(counts[t.key])}</Badge>}
                    </button>
                ))}
                <span className="mx-1 w-px shrink-0 bg-gray-200 dark:bg-white/10" />
                {SECTIONS.map((t) => (
                    <button key={t.key} type="button" onClick={() => { setTab(t.key); setTicked(new Set()); }}
                        className={`inline-flex shrink-0 items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-medium ${tab === t.key ? 'bg-teal-50 text-teal-800 ring-1 ring-teal-600/20 dark:bg-teal-500/15 dark:text-teal-200' : 'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/5'}`}>
                        {t.label}
                        {overview?.counts?.[t.count] > 0 && <Badge tone={t.tone} active={tab === t.key}>{qty(overview.counts[t.count])}</Badge>}
                    </button>
                ))}
            </nav>

            {/* Several ticked: decide them together. */}
            {!isSection(tab) && tickedIds.length > 0 && (
                <div className="flex shrink-0 flex-wrap items-center gap-2 border-b border-teal-200 bg-teal-50 px-3 py-2 text-sm sm:px-5 dark:border-teal-500/20 dark:bg-teal-500/10">
                    <span className="font-semibold text-teal-900 dark:text-teal-100">{tickedIds.length} ticked</span>
                    <button type="button" disabled={busy} onClick={() => setDialog({ kind: 'bulk', approve: true, ids: tickedIds })} className="rounded-lg bg-emerald-600 px-3 py-1.5 font-semibold text-white hover:bg-emerald-700 disabled:opacity-50">Approve</button>
                    <button type="button" disabled={busy} onClick={() => setDialog({ kind: 'bulk', approve: false, ids: tickedIds })} className="rounded-lg border border-gray-300 bg-white px-3 py-1.5 font-semibold text-gray-800 hover:bg-gray-50 disabled:opacity-50 dark:border-white/15 dark:bg-gray-800 dark:text-gray-100">Reject</button>
                    <button type="button" disabled={busy} onClick={() => openRecount(tickedIds)} className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-1.5 font-semibold text-amber-800 hover:bg-amber-100 disabled:opacity-50 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">Recount</button>
                    <button type="button" onClick={() => setTicked(new Set())} className="ml-auto text-teal-800 underline dark:text-teal-200">Clear</button>
                </div>
            )}

            {tab === 'tasks' ? <TasksView data={tasks} isOpen={overview?.isOpen} act={act} preset={preset} onPresetUsed={() => setPreset(null)} />
            : tab === 'notCounted' ? <NotCountedView products={notCounted} isOpen={overview?.isOpen} onCountThese={(p) => { setPreset(p); setTab('tasks'); }} />
            : tab === 'unknown' ? <UnknownView items={unknown} wide={wide} act={act} />
            : rows === null ? <Loading /> : wide ? (
                <main className="flex min-h-0 flex-1">
                    <section className="flex w-[26rem] min-w-[20rem] shrink-0 flex-col border-r border-gray-200 bg-white lg:w-[30rem] dark:border-white/10 dark:bg-gray-900" aria-label="Counts">{listPane}</section>
                    <section className="flex min-w-0 flex-1 flex-col bg-gray-50 dark:bg-gray-950" aria-label="The chosen count">{detailPane}</section>
                </main>
            ) : (
                <main className="flex min-h-0 flex-1 flex-col bg-white dark:bg-gray-900">
                    {phoneDetail && selected ? detailPane : listPane}
                    {!phoneDetail && unflagged > 0 && (
                        <div className="shrink-0 border-t border-gray-200 p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] dark:border-white/10">
                            <button type="button" onClick={() => setDialog({ kind: 'unflagged' })} className="w-full rounded-xl bg-emerald-600 px-4 py-3 text-sm font-bold text-white hover:bg-emerald-700">
                                Approve all not flagged ({unflagged})
                            </button>
                        </div>
                    )}
                </main>
            )}

            {dialog?.kind === 'unflagged' && (
                <ConfirmDialog title={`Approve ${unflagged} not flagged?`} confirmLabel="Approve them"
                    body="Every count waiting that is within the thresholds is approved and corrects stock. Counts you counted yourself are left for someone else."
                    onClose={() => setDialog(null)}
                    onConfirm={() => { setDialog(null); act(() => api.post('/approve-unflagged'), { advanceFrom: Math.max(0, index) }); }} />
            )}
            {dialog?.kind === 'bulk' && (
                <ConfirmDialog title={`${dialog.approve ? 'Approve' : 'Reject'} ${dialog.ids.length} ticked?`} confirmLabel={dialog.approve ? 'Approve them' : 'Reject them'} tone={dialog.approve ? 'emerald' : 'gray'}
                    body={dialog.approve ? 'Each corrects stock by its gap at the moment of counting; sales made since are kept. Any you counted yourself are left for someone else.' : 'Stock is left as it is. The counts stay on record.'}
                    onClose={() => setDialog(null)}
                    onConfirm={() => { const d = dialog; setDialog(null); act(() => api.post('/decide', { ids: d.ids, approve: d.approve }), { advanceFrom: Math.max(0, index) }); }} />
            )}
            {dialog?.kind === 'recount' && (
                <RecountDialog ids={dialog.ids} onClose={() => setDialog(null)}
                    onSend={(assignedTo, due) => { const d = dialog; setDialog(null); act(() => api.post('/recount', { ids: d.ids, assigned_to: assignedTo, due_date: due }), { advanceFrom: Math.max(0, index) }); }} />
            )}

            {dialog?.kind === 'finish' && (
                <ConfirmDialog title="Finish this stock take?" confirmLabel="Finish" tone="gray"
                    body={finishText(overview)}
                    onClose={() => setDialog(null)}
                    onConfirm={() => { setDialog(null); act(() => api.post('/finish')); }} />
            )}
            {dialog?.kind === 'carry' && <CarryOverDialog overview={overview} onClose={() => setDialog(null)} onError={(m) => toast({ ok: false, message: m })} />}

            <Toasts items={toasts} onDismiss={(id) => setToasts((all) => all.filter((t) => t.id !== id))} />
        </div>
    );
}

function Badge({ tone, active, children }) {
    const tones = {
        amber: 'bg-amber-100 text-amber-800 dark:bg-amber-500/20 dark:text-amber-200',
        red: 'bg-red-100 text-red-700 dark:bg-red-500/20 dark:text-red-200',
        green: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/20 dark:text-emerald-200',
        blue: 'bg-sky-100 text-sky-800 dark:bg-sky-500/20 dark:text-sky-200',
        gray: 'bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-300',
    };
    return <span className={`rounded-md px-1.5 py-px text-xs font-semibold tabular-nums ${tones[tone] ?? tones.gray} ${active ? 'ring-1 ring-current/20' : ''}`}>{children}</span>;
}

function Loading() {
    return (
        <div className="flex min-h-0 flex-1" role="status" aria-label="Loading the stock take">
            <div className="w-full space-y-0 md:w-[26rem] md:border-r md:border-gray-200 lg:w-[30rem] dark:md:border-white/10">
                {Array.from({ length: 8 }).map((_, i) => (
                    <div key={i} className="flex items-center gap-3 border-b border-gray-100 px-3 py-3 dark:border-white/5">
                        <div className="flex-1 space-y-1.5"><div className="stm-shimmer h-4 w-3/5" /><div className="stm-shimmer h-3 w-2/5" /></div>
                        <div className="stm-shimmer h-6 w-10" />
                    </div>
                ))}
            </div>
            <div className="hidden flex-1 space-y-4 p-6 md:block">
                <div className="stm-shimmer h-7 w-1/2" />
                <div className="stm-shimmer h-24 w-full" />
                <div className="stm-shimmer h-4 w-2/3" />
                <div className="stm-shimmer h-4 w-1/2" />
            </div>
        </div>
    );
}

function emptyFor(tab) {
    return {
        decide: 'Nothing waiting. Every count handed in has been decided.',
        recount: 'Nothing needs a recount.',
        short: 'No shortages waiting.',
        recounting: 'Nothing is being recounted.',
        approved: 'Nothing approved yet.',
        rejected: 'Nothing rejected.',
        all: 'No counts handed in yet.',
    }[tab] ?? 'Nothing here.';
}

/** What finishing means now, said before it is done. */
function finishText(o) {
    if (!o) return '';
    const parts = [];
    if (o.counts.openTasks > 0) parts.push(`${o.counts.openTasks} task(s) are still out with counters: they must hand in, or be cancelled, first.`);
    if (o.counts.decide > 0) parts.push(`${o.counts.decide} count(s) are waiting for a decision: approve, reject or recount them first.`);
    if (parts.length) return parts.join(' ');
    return o.progress.remaining > 0
        ? `${o.progress.remaining} product(s) were not counted. They stay as they are; you can carry them into a new stock take afterwards.`
        : 'Everything in scope has been counted and decided.';
}

/** A new stock take for what this one left uncounted. */
function CarryOverDialog({ overview, onClose, onError }) {
    const start = new Date().toLocaleDateString('en-CA', { timeZone: 'Africa/Lagos' });
    const week = new Date(Date.now() + 6 * 864e5).toLocaleDateString('en-CA', { timeZone: 'Africa/Lagos' });
    const [form, setForm] = useState({ name: `${CONFIG.stockTake?.name ?? 'Stock take'} — leftovers`, start_date: start, end_date: week });
    const [sending, setSending] = useState(false);

    const send = async () => {
        setSending(true);
        try {
            const { data } = await api.post('/carry-over', form);
            location.href = data.url;
        } catch (e) {
            onError(errorMessage(e));
            setSending(false);
        }
    };

    return (
        <Modal title="Carry the leftovers into a new stock take" onClose={onClose}>
            <p className="mt-2 text-sm text-gray-600 dark:text-gray-300">The new one counts only the {qty(overview?.progress?.remaining ?? 0)} products this one left uncounted.</p>
            <label className="mt-4 block"><span className="text-sm font-medium text-gray-700 dark:text-gray-200">Name</span>
                <input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} className="mt-1 w-full rounded-lg border border-gray-300 p-2.5 text-sm dark:border-white/15 dark:bg-gray-950 dark:text-white" /></label>
            <div className="mt-3 grid grid-cols-2 gap-3">
                <label className="block"><span className="text-sm font-medium text-gray-700 dark:text-gray-200">Starts</span>
                    <input type="date" value={form.start_date} onChange={(e) => setForm({ ...form, start_date: e.target.value })} className="mt-1 w-full rounded-lg border border-gray-300 p-2.5 text-sm dark:border-white/15 dark:bg-gray-950 dark:text-white" /></label>
                <label className="block"><span className="text-sm font-medium text-gray-700 dark:text-gray-200">Ends</span>
                    <input type="date" value={form.end_date} onChange={(e) => setForm({ ...form, end_date: e.target.value })} className="mt-1 w-full rounded-lg border border-gray-300 p-2.5 text-sm dark:border-white/15 dark:bg-gray-950 dark:text-white" /></label>
            </div>
            <div className="mt-5 flex gap-2">
                <button type="button" onClick={onClose} className="flex-1 rounded-xl border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 dark:border-white/15 dark:text-gray-200">Cancel</button>
                <button type="button" disabled={sending || !form.name.trim()} onClick={send} className="flex-1 rounded-xl bg-teal-600 px-4 py-2.5 text-sm font-bold text-white hover:bg-teal-700 disabled:opacity-50">Create it</button>
            </div>
        </Modal>
    );
}

createRoot(document.getElementById('stock-take-manager-root')).render(<App />);
