import { useMemo, useState } from 'react';
import Icon from './Icon';
import { ListSkeleton } from './TasksView';
import VirtualList from './VirtualList';
import { naira, nairaShort, qty } from '../lib/format';

/**
 * In scope and nobody has counted it yet: where it sits and what the books
 * say. Tick some and "Count these" opens a new task with their aisles ticked
 * (a Quick count when they sit on no aisle).
 */
export default function NotCountedView({ products, isOpen, onCountThese }) {
    const [search, setSearch] = useState('');
    const [ticked, setTicked] = useState(() => new Set());

    const shown = useMemo(() => {
        if (!products) return [];
        const words = search.trim().toLowerCase().split(/\s+/).filter(Boolean);
        if (words.length === 0) return products;
        return products.filter((p) => {
            const hay = [p.name, p.sku, ...p.aisles.map((a) => a.label)].join(' ').toLowerCase();
            return words.every((w) => hay.includes(w));
        });
    }, [products, search]);

    if (!products) return <ListSkeleton />;

    const value = products.reduce((s, p) => s + (p.value ?? 0), 0);
    const hasValue = products.some((p) => p.value !== null);
    const tickedProducts = products.filter((p) => ticked.has(p.id));
    const allTicked = shown.length > 0 && shown.every((p) => ticked.has(p.id));

    const countThese = () => {
        const aisleIds = [...new Set(tickedProducts.flatMap((p) => p.aisles.map((a) => a.id)))];
        onCountThese({ aisleIds, quick: aisleIds.length === 0 });
        setTicked(new Set());
    };

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            <div className="flex shrink-0 flex-wrap items-center gap-2 border-b border-gray-200 bg-white px-3 py-2 sm:px-5 dark:border-white/10 dark:bg-gray-900">
                <input type="checkbox" checked={allTicked} onChange={() => setTicked(allTicked ? new Set() : new Set(shown.map((p) => p.id)))} disabled={shown.length === 0}
                    className="h-4 w-4 rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Tick every product shown" />
                <div className="relative min-w-[12rem] flex-1">
                    <Icon name="search" className="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
                    <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Find a product, SKU or aisle"
                        className="w-full rounded-lg border border-gray-200 bg-white py-1.5 pl-8 pr-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 dark:border-white/10 dark:bg-gray-950 dark:text-white" />
                </div>
                <span className="text-sm text-gray-500 dark:text-gray-400">
                    {qty(products.length)} not counted{hasValue ? ` · ${nairaShort(value)} at cost` : ''}
                </span>
            </div>

            {ticked.size > 0 && isOpen && (
                <div className="flex shrink-0 flex-wrap items-center gap-2 border-b border-teal-200 bg-teal-50 px-3 py-2 text-sm sm:px-5 dark:border-teal-500/20 dark:bg-teal-500/10">
                    <span className="font-semibold text-teal-900 dark:text-teal-100">{ticked.size} ticked</span>
                    <button type="button" onClick={countThese} className="rounded-lg bg-teal-600 px-3 py-1.5 font-semibold text-white hover:bg-teal-700">Count these</button>
                    <span className="text-teal-800 dark:text-teal-200">Opens a new task with their aisles ticked.</span>
                    <button type="button" onClick={() => setTicked(new Set())} className="ml-auto text-teal-800 underline dark:text-teal-200">Clear</button>
                </div>
            )}

            <VirtualList items={shown} rowHeight={60} label="Not counted" className="bg-white dark:bg-gray-900"
                empty={<li className="px-6 py-16 text-center text-sm text-gray-500 dark:text-gray-400">{search ? 'Nothing matches that.' : 'Everything in scope has been counted.'}</li>}
                renderRow={(p) => (
                    <li key={p.id} style={{ height: 60 }} className="flex items-center gap-3 border-b border-gray-100 px-3 sm:px-5 dark:border-white/5">
                        <input type="checkbox" checked={ticked.has(p.id)} onChange={() => setTicked((s) => { const n = new Set(s); n.has(p.id) ? n.delete(p.id) : n.add(p.id); return n; })}
                            className="h-4 w-4 shrink-0 rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label={`Tick ${p.name}`} />
                        <div className="min-w-0 flex-1">
                            <p className="truncate font-semibold text-gray-950 dark:text-white">{p.name}</p>
                            <p className="truncate text-xs text-gray-500 dark:text-gray-400">
                                {[p.sku, p.aisles.length ? p.aisles.map((a) => a.label).join(', ') : 'On no aisle'].filter(Boolean).join(' · ')}
                            </p>
                        </div>
                        <div className="shrink-0 text-right">
                            <p className="text-sm font-semibold tabular-nums text-gray-900 dark:text-white">{qty(p.books)}</p>
                            <p className="text-[11px] text-gray-500 dark:text-gray-400">{p.value !== null ? naira(p.value) : 'on the books'}</p>
                        </div>
                    </li>
                )} />
        </div>
    );
}
