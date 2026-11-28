import { useEffect, useRef, useState } from 'react';
import api, { errorMessage } from '../lib/api';
import { today } from '../lib/format';

/** A pop-up in the middle of the screen (a sheet from the bottom on a phone). */
export function Modal({ title, children, onClose, wide = false }) {
    const ref = useRef(null);

    useEffect(() => {
        const onKey = (e) => { if (e.key === 'Escape') onClose(); };
        window.addEventListener('keydown', onKey);
        ref.current?.querySelector('button, select, input, textarea')?.focus();
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);

    return (
        <div className="fixed inset-0 z-50 flex items-end justify-center bg-gray-950/50 sm:items-center sm:p-4" onMouseDown={(e) => { if (e.target === e.currentTarget) onClose(); }}>
            <div ref={ref} role="dialog" aria-modal="true" aria-label={title}
                className={`max-h-[92vh] w-full overflow-y-auto ${wide ? 'max-w-2xl' : 'max-w-md'} rounded-t-2xl bg-white p-5 pb-[max(1.25rem,env(safe-area-inset-bottom))] shadow-xl sm:rounded-2xl dark:bg-gray-900`}>
                <h2 className="text-lg font-bold text-gray-950 dark:text-white">{title}</h2>
                {children}
            </div>
        </div>
    );
}

export function ConfirmDialog({ title, body, confirmLabel, tone = 'emerald', onConfirm, onClose }) {
    const toneClass = tone === 'emerald' ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-gray-800 hover:bg-gray-900 dark:bg-white/15 dark:hover:bg-white/25';

    return (
        <Modal title={title} onClose={onClose}>
            <p className="mt-2 text-sm text-gray-600 dark:text-gray-300">{body}</p>
            <div className="mt-5 flex gap-2">
                <button type="button" onClick={onClose} className="flex-1 rounded-xl border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-white/15 dark:text-gray-200 dark:hover:bg-white/5">Cancel</button>
                <button type="button" onClick={onConfirm} className={`flex-1 rounded-xl px-4 py-2.5 text-sm font-bold text-white ${toneClass}`}>{confirmLabel}</button>
            </div>
        </Modal>
    );
}

/**
 * Who recounts, and by when. Only people who counted none of these are
 * offered: the recount is blind, and a second look by the same eyes is not one.
 */
export function RecountDialog({ ids, onSend, onClose }) {
    const [people, setPeople] = useState(null);
    const [error, setError] = useState(null);
    const [who, setWho] = useState('');
    const [due, setDue] = useState(today());

    useEffect(() => {
        let live = true;
        api.get('/recount-people', { params: { ids } })
            .then(({ data }) => { if (live) { setPeople(data.people); if (data.people.length === 1) setWho(String(data.people[0].id)); } })
            .catch((e) => live && setError(errorMessage(e)));
        return () => { live = false; };
    }, [ids]);

    return (
        <Modal title={ids.length === 1 ? 'Send to recount' : `Send ${ids.length} to recount`} onClose={onClose}>
            <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">Not anyone who counted it. They will not see the first count.</p>

            {error && <p className="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-700 dark:bg-red-500/10 dark:text-red-300">{error}</p>}

            {people === null && !error && (
                <div className="mt-4 space-y-2"><div className="stm-shimmer h-10 w-full" /><div className="stm-shimmer h-10 w-full" /></div>
            )}

            {people !== null && people.length === 0 && (
                <p className="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-200">
                    Nobody else here can count. Add a counter or give someone Perform Stock Takes first.
                </p>
            )}

            {people !== null && people.length > 0 && (
                <div className="mt-4 space-y-3">
                    <label className="block">
                        <span className="text-sm font-medium text-gray-700 dark:text-gray-200">Who recounts</span>
                        <select value={who} onChange={(e) => setWho(e.target.value)}
                            className="mt-1 w-full rounded-lg border border-gray-300 bg-white p-2.5 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 dark:border-white/15 dark:bg-gray-950 dark:text-white">
                            <option value="">Choose a person</option>
                            {people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                        </select>
                    </label>
                    <label className="block">
                        <span className="text-sm font-medium text-gray-700 dark:text-gray-200">Due</span>
                        <input type="date" value={due} onChange={(e) => setDue(e.target.value)} min={today()}
                            className="mt-1 w-full rounded-lg border border-gray-300 bg-white p-2.5 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 dark:border-white/15 dark:bg-gray-950 dark:text-white" />
                    </label>
                </div>
            )}

            <div className="mt-5 flex gap-2">
                <button type="button" onClick={onClose} className="flex-1 rounded-xl border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-white/15 dark:text-gray-200 dark:hover:bg-white/5">Cancel</button>
                <button type="button" disabled={!who} onClick={() => onSend(Number(who), due)}
                    className="flex-1 rounded-xl bg-amber-500 px-4 py-2.5 text-sm font-bold text-white hover:bg-amber-600 disabled:opacity-50">Send to recount</button>
            </div>
        </Modal>
    );
}

/** What just happened, at the bottom of the screen for a few seconds. */
export function Toasts({ items, onDismiss }) {
    return (
        <div className="pointer-events-none fixed inset-x-0 bottom-24 z-50 flex flex-col items-center gap-2 px-4 md:bottom-6" aria-live="polite">
            {items.map((t) => (
                <div key={t.id} role="status" onClick={() => onDismiss(t.id)}
                    className={`pointer-events-auto max-w-md cursor-pointer rounded-xl px-4 py-3 text-sm shadow-lg ${t.ok ? 'bg-gray-900 text-white dark:bg-white dark:text-gray-900' : 'bg-red-600 text-white'}`}>
                    <p className="font-semibold">{t.message}</p>
                    {t.detail && <p className="mt-0.5 opacity-80">{t.detail}</p>}
                </div>
            ))}
        </div>
    );
}
