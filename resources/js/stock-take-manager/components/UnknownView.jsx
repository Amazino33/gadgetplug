import { useEffect, useState } from 'react';
import api from '../lib/api';
import { when } from '../lib/format';
import { ConfirmDialog } from './Dialogs';
import Icon from './Icon';
import { ListSkeleton } from './TasksView';

/**
 * Barcodes the system did not know, found while counting. Each one is linked
 * to a product the shop has (as another barcode, or its main one), created as
 * a new product, or set aside. List on the left, the chosen one on the right
 * (one at a time on a phone).
 */
export default function UnknownView({ items, wide, act }) {
    const [selectedId, setSelectedId] = useState(null);
    const [phoneDetail, setPhoneDetail] = useState(false);
    const [ticked, setTicked] = useState(() => new Set());
    const [confirm, setConfirm] = useState(null);

    const selected = items?.find((i) => i.id === selectedId) ?? null;

    useEffect(() => {
        if (!items) return;
        if (!selected && items.length > 0 && wide) setSelectedId(items[0].id);
        if (!selected && !wide && phoneDetail && items.length === 0) setPhoneDetail(false);
    }, [items, selected, wide, phoneDetail]);

    if (!items) return <ListSkeleton />;

    // After it is dealt with, on to the next one.
    const done = async (request) => {
        const index = items.findIndex((i) => i.id === selectedId);
        const ok = await act(request);
        if (ok) {
            const rest = items.filter((i) => i.id !== selectedId);
            const next = rest[Math.min(Math.max(0, index), rest.length - 1)];
            setSelectedId(next?.id ?? null);
            if (!next) setPhoneDetail(false);
        }
    };

    const list = (
        <div className="flex min-h-0 flex-1 flex-col">
            {ticked.size > 0 && (
                <div className="flex shrink-0 items-center gap-2 border-b border-teal-200 bg-teal-50 px-3 py-2 text-sm dark:border-teal-500/20 dark:bg-teal-500/10">
                    <span className="font-semibold text-teal-900 dark:text-teal-100">{ticked.size} ticked</span>
                    <button type="button" onClick={() => setConfirm([...ticked])} className="rounded-lg border border-gray-300 bg-white px-3 py-1.5 font-semibold text-gray-800 dark:border-white/15 dark:bg-gray-800 dark:text-gray-100">Ignore them</button>
                    <button type="button" onClick={() => setTicked(new Set())} className="ml-auto text-teal-800 underline dark:text-teal-200">Clear</button>
                </div>
            )}
            <ul className="min-h-0 flex-1 overflow-y-auto">
                {items.length === 0 && <li className="px-6 py-16 text-center text-sm text-gray-500 dark:text-gray-400">No unknown barcodes waiting.</li>}
                {items.map((i) => (
                    <li key={i.id} onClick={() => { setSelectedId(i.id); if (!wide) setPhoneDetail(true); }}
                        className={`stm-row flex cursor-pointer items-center gap-3 border-b border-gray-100 px-3 py-2.5 dark:border-white/5 ${i.id === selectedId && wide ? 'bg-teal-50 shadow-[inset_3px_0_0] shadow-teal-600 dark:bg-teal-500/10' : 'hover:bg-gray-50 dark:hover:bg-white/5'}`}>
                        <input type="checkbox" checked={ticked.has(i.id)} onClick={(e) => e.stopPropagation()} onChange={() => setTicked((s) => { const n = new Set(s); n.has(i.id) ? n.delete(i.id) : n.add(i.id); return n; })}
                            className="h-4 w-4 shrink-0 rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label={`Tick ${i.name}`} />
                        {i.photo ? <img src={i.photo} alt="" loading="lazy" className="h-10 w-10 shrink-0 rounded-lg object-cover" /> : <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-amber-50 text-amber-500 dark:bg-amber-500/10">?</span>}
                        <div className="min-w-0 flex-1">
                            <p className="truncate font-semibold text-gray-950 dark:text-white">{i.name}</p>
                            <p className="truncate text-xs text-gray-500 dark:text-gray-400">{[i.barcode ?? 'No barcode', i.aisle, i.by].filter(Boolean).join(' · ')}</p>
                        </div>
                        <Icon name="chevronRight" className="h-4 w-4 shrink-0 text-gray-300 md:hidden" />
                    </li>
                ))}
            </ul>
        </div>
    );

    const detail = selected ? <UnknownDetail key={selected.id} item={selected} onDone={done} onIgnore={() => setConfirm([selected.id])} onBack={() => setPhoneDetail(false)} /> : (
        <div className="flex flex-1 items-center justify-center p-8 text-center text-sm text-gray-500 dark:text-gray-400">{items.length ? 'Pick a barcode on the left.' : 'Nothing waiting.'}</div>
    );

    return (
        <>
            {wide ? (
                <main className="flex min-h-0 flex-1">
                    <section className="flex w-[26rem] shrink-0 flex-col border-r border-gray-200 bg-white lg:w-[30rem] dark:border-white/10 dark:bg-gray-900">{list}</section>
                    <section className="flex min-w-0 flex-1 flex-col">{detail}</section>
                </main>
            ) : (
                <main className="flex min-h-0 flex-1 flex-col bg-white dark:bg-gray-900">{phoneDetail && selected ? detail : list}</main>
            )}
            {confirm && (
                <ConfirmDialog title={confirm.length === 1 ? 'Set this barcode aside?' : `Set ${confirm.length} aside?`} confirmLabel="Ignore" tone="gray"
                    body="It leaves this list. Nothing changes in stock."
                    onClose={() => setConfirm(null)}
                    onConfirm={() => { const ids = confirm; setConfirm(null); setTicked(new Set()); done(() => api.post('/unknown/ignore', { ids })); }} />
            )}
        </>
    );
}

/** One unknown barcode: what the counter wrote, the likeliest products, a search, and the three ways to deal with it. */
function UnknownDetail({ item, onDone, onIgnore, onBack }) {
    const [q, setQ] = useState('');
    const [products, setProducts] = useState(null);
    const [creating, setCreating] = useState(false);
    const [form, setForm] = useState({ name: item.name, price: '', base_unit: '' });

    useEffect(() => {
        let live = true;
        setProducts(null);
        const t = setTimeout(() => {
            api.get(`/unknown/${item.id}/matches`, { params: { q } }).then(({ data }) => live && setProducts(data.products)).catch(() => live && setProducts([]));
        }, q ? 250 : 0);
        return () => { live = false; clearTimeout(t); };
    }, [item.id, q]);

    const link = (id, asMain = false) => onDone(() => api.post(`/unknown/${item.id}/link`, { product_id: id, as_main: asMain }));

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            <div className="flex shrink-0 items-center gap-2 border-b border-gray-200 px-2 py-2 md:hidden dark:border-white/10">
                <button type="button" onClick={onBack} className="rounded-lg p-2 text-gray-600 dark:text-gray-300" aria-label="Back to the list"><Icon name="back" /></button>
                <span className="text-sm text-gray-500">Not in the system</span>
            </div>
            <div className="min-h-0 flex-1 overflow-y-auto">
                <div className="space-y-4 p-4 sm:p-6">
                    <div className="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-3 dark:border-amber-500/20 dark:bg-amber-500/10">
                        {item.photo ? <a href={item.photo} target="_blank" rel="noreferrer"><img src={item.photo} alt="" className="h-20 w-20 rounded-lg object-cover" /></a>
                            : <span className="flex h-20 w-20 shrink-0 items-center justify-center rounded-lg bg-white text-2xl text-amber-400 dark:bg-gray-800">?</span>}
                        <div className="min-w-0">
                            <p className="text-xs font-semibold uppercase tracking-wide text-amber-700 dark:text-amber-400">The counter wrote</p>
                            <p className="text-xl font-bold text-gray-950 dark:text-white">{item.name}</p>
                            {item.barcode && <p className="text-sm text-gray-700 dark:text-gray-200">Barcode <span className="font-mono font-semibold">{item.barcode}</span></p>}
                            <p className="text-sm text-gray-600 dark:text-gray-300">{[item.aisle, item.by, when(item.at)].filter(Boolean).join(' · ')}</p>
                        </div>
                    </div>

                    {!creating ? (
                        <>
                            <div className="relative">
                                <Icon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
                                <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Search by name, SKU or barcode"
                                    className="w-full rounded-xl border border-gray-300 bg-white py-2.5 pl-9 pr-3 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 dark:border-white/15 dark:bg-gray-950 dark:text-white" />
                            </div>
                            <p className="text-sm font-medium text-gray-700 dark:text-gray-300">{q ? `Products matching “${q}”` : `Most like “${item.name}”`}</p>
                            <ul className="divide-y divide-gray-100 overflow-hidden rounded-xl border border-gray-200 bg-white dark:divide-white/5 dark:border-white/10 dark:bg-gray-900">
                                {products === null && <li className="space-y-2 p-3"><div className="stm-shimmer h-10 w-full" /><div className="stm-shimmer h-10 w-full" /></li>}
                                {products?.length === 0 && <li className="p-4 text-center text-sm text-gray-500">No product matches. Try fewer letters, or create it below.</li>}
                                {products?.map((p) => (
                                    <li key={p.id} className="flex flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2.5 sm:flex-nowrap">
                                        {p.image ? <img src={p.image} alt="" loading="lazy" className="h-11 w-11 shrink-0 rounded-lg object-cover" /> : <span className="h-11 w-11 shrink-0 rounded-lg bg-gray-100 dark:bg-gray-800" />}
                                        <div className="min-w-0 flex-1">
                                            <p className="font-semibold text-gray-950 dark:text-white">{p.name}</p>
                                            <p className="text-sm text-gray-500 dark:text-gray-400">{[p.sku, `₦${Number(p.price).toLocaleString('en-NG')}`, p.stock === null ? 'none here' : `${p.stock} in stock here`].filter(Boolean).join(' · ')}</p>
                                            <p className="text-xs text-gray-500 dark:text-gray-400">{p.barcode ? <>Barcode <span className="font-mono text-gray-700 dark:text-gray-300">{p.barcode}</span></> : 'No barcode yet'}</p>
                                        </div>
                                        <div className="flex w-full shrink-0 gap-2 sm:w-auto">
                                            {item.barcode && p.barcode ? (
                                                <>
                                                    <button type="button" onClick={() => link(p.id)} title={`Keeps its barcode(s) and adds ${item.barcode}: all scan as this product`} className="rounded-lg bg-teal-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-teal-700">+ Add as another barcode</button>
                                                    <button type="button" onClick={() => link(p.id, true)} title={`${item.barcode} becomes the main barcode; ${p.barcode} still scans`} className="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-white/15 dark:text-gray-200">Make main</button>
                                                </>
                                            ) : (
                                                <button type="button" onClick={() => link(p.id)} className="rounded-lg bg-teal-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-teal-700">{item.barcode ? 'Give barcode' : 'Link'}</button>
                                            )}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </>
                    ) : (
                        <div className="space-y-3 rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                            <p className="font-semibold text-gray-900 dark:text-white">New product{item.barcode ? ` with barcode ${item.barcode}` : ''}</p>
                            <label className="block"><span className="text-sm text-gray-700 dark:text-gray-200">Name</span>
                                <input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} className="mt-1 w-full rounded-lg border border-gray-300 p-2.5 text-sm dark:border-white/15 dark:bg-gray-950 dark:text-white" /></label>
                            <div className="grid grid-cols-2 gap-3">
                                <label className="block"><span className="text-sm text-gray-700 dark:text-gray-200">Selling price (₦)</span>
                                    <input type="number" min="0" inputMode="decimal" value={form.price} onChange={(e) => setForm({ ...form, price: e.target.value })} className="mt-1 w-full rounded-lg border border-gray-300 p-2.5 text-sm dark:border-white/15 dark:bg-gray-950 dark:text-white" /></label>
                                <label className="block"><span className="text-sm text-gray-700 dark:text-gray-200">Sold by</span>
                                    <input value={form.base_unit} placeholder="Piece" onChange={(e) => setForm({ ...form, base_unit: e.target.value })} className="mt-1 w-full rounded-lg border border-gray-300 p-2.5 text-sm dark:border-white/15 dark:bg-gray-950 dark:text-white" /></label>
                            </div>
                            <div className="flex gap-2">
                                <button type="button" onClick={() => setCreating(false)} className="flex-1 rounded-xl border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 dark:border-white/15 dark:text-gray-200">Back to matches</button>
                                <button type="button" disabled={!form.name.trim() || form.price === ''} onClick={() => onDone(() => api.post(`/unknown/${item.id}/create`, { ...form, base_unit: form.base_unit || null }))}
                                    className="flex-1 rounded-xl bg-teal-600 px-4 py-2.5 text-sm font-bold text-white hover:bg-teal-700 disabled:opacity-50">Create the product</button>
                            </div>
                        </div>
                    )}
                </div>
            </div>
            <div className="flex shrink-0 gap-2 border-t border-gray-200 bg-white p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:px-6 dark:border-white/10 dark:bg-gray-900">
                {!creating && <button type="button" onClick={() => setCreating(true)} className="flex-1 rounded-xl border border-teal-300 bg-teal-50 px-3 py-3 text-sm font-bold text-teal-800 hover:bg-teal-100 dark:border-teal-500/30 dark:bg-teal-500/10 dark:text-teal-200">+ Create as a new product</button>}
                <button type="button" onClick={onIgnore} className="flex-1 rounded-xl border border-gray-300 bg-white px-3 py-3 text-sm font-bold text-gray-700 hover:bg-gray-50 dark:border-white/15 dark:bg-gray-800 dark:text-gray-200">Ignore</button>
            </div>
        </div>
    );
}
