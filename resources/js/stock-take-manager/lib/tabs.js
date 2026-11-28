/**
 * The lists on the left, each a question a manager asks. "To decide" first:
 * it is why the app is opened. Counts come from the rows the app holds, so
 * they change the moment a decision is made.
 */
export const TABS = [
    { key: 'decide', label: 'To decide', tone: 'amber', match: (r) => r.status === 'pending' },
    { key: 'recount', label: 'Recount needed', tone: 'red', match: (r) => r.status === 'pending' && r.needsRecount },
    { key: 'short', label: 'Shortages', tone: 'red', match: (r) => r.status === 'pending' && r.gap < 0 },
    { key: 'recounting', label: 'Being recounted', tone: 'blue', match: (r) => r.status === 'sent_to_recount' },
    { key: 'approved', label: 'Approved', tone: 'green', match: (r) => r.status === 'approved' },
    { key: 'rejected', label: 'Rejected', tone: 'gray', match: (r) => r.status === 'rejected' },
    { key: 'all', label: 'All', tone: 'gray', match: () => true },
];

/** The rest of running a stock take: each its own screen, loaded when opened. */
export const SECTIONS = [
    { key: 'tasks', label: 'Tasks', count: 'openTasks', tone: 'blue' },
    { key: 'notCounted', label: 'Not counted', count: 'notCounted', tone: 'gray' },
    { key: 'unknown', label: 'Not in the system', count: 'unknown', tone: 'amber' },
];

export const isSection = (key) => SECTIONS.some((s) => s.key === key);

export function tabByKey(key) {
    return TABS.find((t) => t.key === key) ?? TABS[0];
}

/** Rows of a list, narrowed by what was typed (product, counter or aisle). */
export function visibleRows(rows, tabKey, search) {
    const tab = tabByKey(tabKey);
    const words = search.trim().toLowerCase().split(/\s+/).filter(Boolean);

    return rows.filter((r) => {
        if (!tab.match(r)) return false;
        if (words.length === 0) return true;
        const hay = [r.product, r.counter, ...(r.aisles ?? [])].join(' ').toLowerCase();
        return words.every((w) => hay.includes(w));
    });
}

export const STATUS = {
    pending: ['To decide', 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300'],
    approved: ['Approved', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300'],
    rejected: ['Rejected', 'bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-300'],
    sent_to_recount: ['Being recounted', 'bg-sky-100 text-sky-800 dark:bg-sky-500/15 dark:text-sky-300'],
};
