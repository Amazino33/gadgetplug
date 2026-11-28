import { memo } from 'react';
import Icon from './Icon';
import VirtualList from './VirtualList';
import { gap, gapTone, naira, qty, when } from '../lib/format';
import { STATUS } from '../lib/tabs';

const ROW = 68;

/**
 * The list on the left (all of the screen on a phone): one short row per
 * count, the gap as the thing to look at, tick boxes for doing several at
 * once. Only the rows on screen are drawn, so thousands stay quick.
 */
export default function ResultList({ rows, selectedId, ticked, onSelect, onTick, onTickAll, search, onSearch, emptyText }) {
    const allTicked = rows.length > 0 && rows.every((r) => ticked.has(r.id));
    const selectedIndex = rows.findIndex((r) => r.id === selectedId);

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            <div className="flex shrink-0 items-center gap-2 border-b border-gray-200 px-3 py-2 dark:border-white/10">
                <input type="checkbox" checked={allTicked} onChange={() => onTickAll(!allTicked)} disabled={rows.length === 0}
                    className="h-4 w-4 rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Tick every row in this list" title="Tick all" />
                <div className="relative flex-1">
                    <Icon name="search" className="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
                    <input type="search" value={search} onChange={(e) => onSearch(e.target.value)} placeholder="Find a product, counter or aisle"
                        className="w-full rounded-lg border border-gray-200 bg-white py-1.5 pl-8 pr-2 text-sm placeholder:text-gray-400 focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 dark:border-white/10 dark:bg-gray-950 dark:text-white" />
                </div>
                <span className="shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400">{qty(rows.length)}</span>
            </div>

            <VirtualList items={rows} rowHeight={ROW} selectedIndex={selectedIndex} label="Counts"
                empty={<li className="px-6 py-16 text-center text-sm text-gray-500 dark:text-gray-400">{emptyText}</li>}
                renderRow={(r) => (
                    <Row key={r.id} r={r} selected={r.id === selectedId} ticked={ticked.has(r.id)} onSelect={onSelect} onTick={onTick} />
                )} />
        </div>
    );
}

const Row = memo(function Row({ r, selected, ticked, onSelect, onTick }) {
    const chips = [
        r.status !== 'pending' ? [STATUS[r.status]?.[0], STATUS[r.status]?.[1]] : null,
        ...r.flags.map((f) => [f, f.startsWith('Late') || f === 'Recount needed'
            ? 'bg-red-50 text-red-700 dark:bg-red-500/10 dark:text-red-300'
            : 'bg-gray-100 text-gray-600 dark:bg-white/10 dark:text-gray-300']),
    ].filter(Boolean);

    return (
        <li role="option" aria-selected={selected} style={{ height: ROW }}
            className={`flex cursor-pointer items-center gap-3 border-b border-gray-100 px-3 dark:border-white/5 ${selected ? 'bg-teal-50 shadow-[inset_3px_0_0] shadow-teal-600 dark:bg-teal-500/10' : 'hover:bg-gray-50 dark:hover:bg-white/5'}`}
            onClick={() => onSelect(r.id)}>
            <input type="checkbox" checked={ticked} onChange={() => onTick(r.id)} onClick={(e) => e.stopPropagation()}
                className="h-4 w-4 shrink-0 rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label={`Tick ${r.product}`} />
            <div className="min-w-0 flex-1">
                <p className="truncate font-semibold text-gray-950 dark:text-white">{r.product}</p>
                <p className="flex min-w-0 items-center gap-1 text-xs text-gray-500 dark:text-gray-400">
                    {chips.map(([text, tone]) => <span key={text} className={`shrink-0 rounded px-1.5 py-px text-[11px] font-semibold ${tone}`}>{text}</span>)}
                    <span className="truncate">{[r.aisles?.join(', '), r.counter, when(r.countedAt)].filter(Boolean).join(' · ')}</span>
                </p>
            </div>
            <div className="shrink-0 text-right">
                <p className={`text-base font-bold tabular-nums ${gapTone(r.gap)}`}>{gap(r.gap)}</p>
                <p className="text-[11px] tabular-nums text-gray-500 dark:text-gray-400">
                    {r.value !== null && Number(r.value) !== 0 ? naira(r.value, { sign: true }) : `${qty(r.counted)} / ${qty(r.books)}`}
                </p>
            </div>
            <Icon name="chevronRight" className="h-4 w-4 shrink-0 text-gray-300 md:hidden" />
        </li>
    );
});
