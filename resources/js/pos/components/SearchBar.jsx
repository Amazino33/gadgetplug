import { useState, useRef, useEffect, useCallback, forwardRef, useImperativeHandle } from 'react';
import { db } from '../lib/db';
import api from '../lib/api';
import { createLatestSearch } from '../lib/latestSearch';
import { highlightIndexFor, selectionForEnter } from '../lib/searchSelection';
import { createBurstTracker, looksLikeBarcode, scanFor } from '../lib/scanSignal';
import { formatQty } from '../lib/halves';
import { searchDevice, upsertSearchIndex, removeFromSearchIndex } from '../lib/searchIndex';
import { rankProducts } from '../../shared/productSearch';
import { createSearchLearner } from '../../shared/searchLearning';

// How long after the device's answer the server is asked. Long enough that
// someone still typing does not send a request per letter.
const SERVER_DELAY_MS = 250;

// How long a keystroke waits before the device searches. Short enough that a
// cashier sees the list follow every letter, as on Aronium; long enough that
// a scanner's burst of digits (a few ms apart) is one search, not thirteen.
const TYPING_DELAY_MS = 30;

// The server caps a search at this many; under it, its answer is the whole list.
const SERVER_LIMIT = 20;

/**
 * The server's answer laid over what is on screen, without moving anything:
 * every row keeps its place with the server's fresh figures; a row the server
 * no longer sells is kept, marked unavailable (unless only the device could
 * have matched it — a forgiven typo — when its absence proves nothing); and
 * what only the server found goes underneath, in this search's own order.
 */
export function steadyMerge(shown, data, q, unprunable = new Set()) {
    const live = new Map(data.map((p) => [p.id, p]));
    const complete = data.length < SERVER_LIMIT;

    const kept = shown.map((p) => {
        if (live.has(p.id)) return live.get(p.id);
        if (complete && !unprunable.has(p.id)) return { ...p, unavailable: true };
        return p;
    });

    const onScreen = new Set(shown.map((p) => p.id));
    const added = rankProducts(data.filter((p) => !onScreen.has(p.id)), q, { preferInStock: true });

    return [...kept, ...added].slice(0, SERVER_LIMIT);
}

const SearchBar = forwardRef(function SearchBar({
    vendorId,
    onSelect,
    autoFocus = true,
    // Off by default. See searchSelection.js — highlighting a row nobody
    // pointed at is only safe on a bar driven by a hardware keyboard, and
    // POS turns it on for that one alone.
    autoHighlight = false,
    // Opt-in: without it this bar does no scan detection at all and Enter
    // obeys the pick rules only. A bar with nowhere to put a scan should not
    // be inventing one.
    onScan = null,
}, ref) {
    const [query, setQuery]     = useState('');
    const [results, setResults] = useState([]);
    const [open, setOpen]       = useState(false);
    const [activeIndex, setActiveIndex] = useState(-1);
    const [scanMiss, setScanMiss]       = useState('');
    const [scanMissWhy, setScanMissWhy] = useState(null);
    // { q, here, products: [{ id, name, branch }] } — see findElsewhere.
    const [elsewhere, setElsewhere]     = useState(null);
    const inputRef              = useRef(null);
    const debounceRef           = useRef(null);
    const rootRef               = useRef(null);
    const scanMissTimerRef      = useRef(null);
    const serverTimerRef        = useRef(null);
    const resultsRef            = useRef([]);
    const listRef               = useRef(null);

    // The text that `results` is currently the answer to. Enter needs to know
    // whether what is on screen describes what is in the box, because a
    // scanner reaches the Enter key long before the search debounce does.
    const settledRef            = useRef('');

    // See latestSearch.js — the local lookup and the network fallback take
    // unrelated amounts of time, so answers can come back in a different
    // order than the searches that asked for them started in.
    const latestSearch = useRef(createLatestSearch()).current;

    // See scanSignal.js — measures how fast characters are arriving, which is
    // what tells an alphanumeric scan from someone typing a product name.
    const burst = useRef(createBurstTracker()).current;

    // See searchLearning.js — a word that found nothing, then a product
    // found another way, teaches the shop's search that word. Reported in the
    // background; a till offline simply teaches nothing.
    const vendorRef = useRef(vendorId);
    vendorRef.current = vendorId;
    const learner = useRef(createSearchLearner((productId, term) => {
        if (!navigator.onLine) return;
        api.post(`/products/${productId}/search-shortcut`, { vendor_id: vendorRef.current, term }).catch(() => {});
    })).current;

    useImperativeHandle(ref, () => ({
        focus: () => inputRef.current?.focus(),
        // The till hands the keyboard away when something covers it. Without
        // this, a popup that fails to take focus leaves the cashier typing a
        // quantity into the search box behind it, where the characters are
        // both invisible and wrong.
        blur:  () => inputRef.current?.blur(),
    }));

    // Closing on the input's own blur is unreliable on a touchscreen — the
    // keyboard opening and closing fires focus events of its own, and a
    // scroll inside the list can steal focus without the cashier having
    // dismissed anything. So the panel closes on a tap outside it instead,
    // which is the only gesture that actually means "I'm done here", and it
    // closes every panel below, not just the results list.
    useEffect(() => {
        const closeOnOutsideTap = (e) => {
            if (rootRef.current && !rootRef.current.contains(e.target)) {
                setOpen(false);
            }
        };

        document.addEventListener('pointerdown', closeOnOutsideTap);

        return () => document.removeEventListener('pointerdown', closeOnOutsideTap);
    }, []);

    useEffect(() => () => {
        clearTimeout(debounceRef.current);
        clearTimeout(scanMissTimerRef.current);
        clearTimeout(serverTimerRef.current);
    }, []);

    useEffect(() => { resultsRef.current = results; }, [results]);

    /**
     * Returns the results it settled on, so Enter can act on them without
     * waiting a render for the state to come back — or null if a newer
     * search overtook this one, in which case its answer means nothing.
     */
    const search = useCallback(async (q) => {
        const token = latestSearch.start();
        const trimmed = q.trim();

        if (!trimmed) {
            setResults([]); setOpen(false); setActiveIndex(-1);
            settledRef.current = '';
            return [];
        }

        // The panel comes down as soon as there is something being searched
        // for, and stays down until the cashier picks something, clears the
        // box, presses Escape, or taps away. It is deliberately NOT tied to
        // whether there are results: doing that meant a search with no local
        // match rendered nothing at all — not "no matches", nothing — since
        // every panel below is gated on this.
        setOpen(true);
        setActiveIndex(-1);

        // The device first — instant and offline-capable, and re-seeded on
        // every login, so it's usually the whole answer. Codes (a barcode, a
        // unit's own code, a SKU) come first; then names, any word order,
        // best sellers first (see shared/productSearch.js).
        const { products: local, unprunable } = await searchDevice(trimmed, 10);

        // A newer search has started since this one began — its answer is
        // no longer relevant to what's on screen, so it's dropped rather
        // than shown.
        if (!latestSearch.isCurrent(token)) return null;

        setResults(local);
        settledRef.current = trimmed;
        learner.searched(trimmed, local.length);

        clearTimeout(serverTimerRef.current);
        serverTimerRef.current = setTimeout(() => askServer(trimmed, token, local, unprunable), SERVER_DELAY_MS);

        return local;
    }, [vendorId, latestSearch]); // eslint-disable-line react-hooks/exhaustive-deps

    /**
     * The device's catalogue is only reloaded every ten minutes, so a restock
     * or a new product can be invisible to it for that long. The server is
     * asked behind every search to close that gap — but in the background.
     *
     * Its answer never moves a row. It used to reorder the list, add rows
     * above and take rows out, a moment after the cashier had read it and
     * was reaching for one — "the list jumping". Now each row on screen stays
     * where it is with its figures refreshed; a product the server no longer
     * sells stays in its place marked unavailable and cannot be added; and
     * anything only the server knew is added at the bottom.
     *
     * An earlier version made Enter wait for this answer and swapped the list
     * out from under the cashier with a spinner while it came, which made
     * every scan as slow as the connection. Nothing waits on it now: the
     * device's answer is already on screen and Enter acts on that. When the
     * server answers, the list is corrected in place, the highlight stays on
     * the same product, and the device's copy is updated so the next scan
     * and the cart's quantity cap read today's stock too.
     */
    const askServer = async (q, token, local, unprunable = new Set()) => {
        if (!navigator.onLine) return;

        let data;
        try {
            ({ data } = await api.get('/products/search', {
                params: { vendor_id: vendorId, q },
                timeout: 5000,
            }));
        } catch {
            return; // offline or too slow — what the device knows is already showing
        }

        if (!Array.isArray(data)) return;

        // The device's copy is corrected even if the cashier has moved on:
        // the figures are just as true for the next search or scan.
        try {
            await db.products.bulkPut(data);
            upsertSearchIndex(data);

            // The server caps a search at 20; under that, its answer is the
            // whole list, so anything the device matched that it left out is
            // sold out, unpublished or moved — and must stop being offered.
            // Except a device match the server could not have made (a typo
            // forgiven, a word joined up): its absence proves nothing.
            if (data.length < SERVER_LIMIT) {
                const live = new Set(data.map((p) => p.id));
                const gone = local.filter((p) => !live.has(p.id) && !unprunable.has(p.id)).map((p) => p.id);
                if (gone.length) {
                    await db.products.bulkDelete(gone);
                    removeFromSearchIndex(gone);
                }
            }
        } catch { /* the device's copy stays as it was; the next reload fixes it */ }

        // The list only changes if it is still the answer to what is typed.
        if (!latestSearch.isCurrent(token)) return;
        if (inputRef.current && inputRef.current.value.trim() !== q) return;

        setResults(steadyMerge(resultsRef.current, data, q, unprunable));

        // Nothing here at all: it may live at another branch. A cashier signed
        // in to the wrong one saw only "No product matches" and created the
        // product again — so say where it is.
        if (data.length === 0 && local.length === 0 && q.length >= 2) {
            const found = await findElsewhere(q);

            if (!found || !latestSearch.isCurrent(token)) return;
            if (inputRef.current && inputRef.current.value.trim() !== q) return;

            setElsewhere(found);
        }
    };

    /**
     * Products matching `q` at this shop's other branches, or null. Online
     * only, and only after a search found nothing here.
     */
    const findElsewhere = async (q) => {
        try {
            const { data } = await api.get('/products/elsewhere', {
                params: { vendor_id: vendorId, q },
                timeout: 5000,
            });

            return Array.isArray(data?.products) && data.products.length
                ? { q, here: data.here, products: data.products }
                : null;
        } catch {
            return null;
        }
    };

    // Everything Enter does ends here: the box empty and ready for the next
    // product, with no stale debounced search still in flight to reopen the
    // panel a moment later behind whatever just opened.
    const reset = () => {
        clearTimeout(debounceRef.current);
        clearTimeout(serverTimerRef.current);
        // Retires whatever search is in flight, so a server answer landing
        // after a pick cannot reopen the list behind the quantity box.
        latestSearch.start();
        burst.reset();
        settledRef.current = '';
        setQuery('');
        setResults([]);
        setOpen(false);
        setActiveIndex(-1);
    };

    const pick = (product) => {
        // Sold out or taken off sale since the till last loaded: shown so the
        // list does not jump, but not for sale.
        if (product.unavailable) return;

        learner.picked(product, query, resultsRef.current.findIndex((p) => p.id === product.id));
        reset();
        onSelect(product);

        // Deliberately does NOT grab focus back. Picking a product opens the
        // quantity box, and this used to steal the caret out of it a tick
        // later — the box would highlight its "1" and then quietly lose the
        // keyboard, so a typed quantity went nowhere. The till decides where
        // focus belongs (POS.jsx): back here once nothing is covering it,
        // which includes the moment the quantity box closes.
    };

    // A scan is one action. Nothing opens, nothing has to be confirmed, and
    // the caret never leaves this box — so the next scan just goes.
    const takeScan = (product) => {
        learner.reset();
        reset();
        onScan(product);
        inputRef.current?.focus();
    };

    const reportUnknownBarcode = (barcode, why = null) => {
        // Cleared, not left in the box: a scanner sends its payload and an
        // Enter with no regard for what is already there, so leaving the
        // missed barcode behind means the next scan arrives concatenated
        // onto it and misses too. The message carries the digits instead.
        reset();
        setScanMiss(barcode);
        setScanMissWhy(why);
        inputRef.current?.focus();

        // Brief, because it is a note and not a decision. It also clears on
        // the next keystroke — whichever comes first. A reason gets longer,
        // because somebody has to read it and act on it.
        clearTimeout(scanMissTimerRef.current);
        scanMissTimerRef.current = setTimeout(() => setScanMiss(''), why ? 10000 : 4000);
    };

    /**
     * Why a code the shop does know is not on sale here — a draft, hidden
     * from the Sales Point, at another branch, out of stock — or null when the
     * shop has no such code at all. Online only; offline the till can only
     * say it does not know the code.
     */
    const whyNotSellable = async (code) => {
        if (!navigator.onLine) return null;

        try {
            const { data } = await api.get('/products/why-not-sellable', {
                params: { vendor_id: vendorId, code },
                timeout: 3000,
            });

            return data?.found && data.reason ? { name: data.name, reason: data.reason } : null;
        } catch {
            return null;
        }
    };

    const onChange = (e) => {
        const q = e.target.value;
        burst.record(Date.now());
        setQuery(q);
        setScanMiss('');
        clearTimeout(debounceRef.current);
        debounceRef.current = setTimeout(() => search(q), TYPING_DELAY_MS);
    };

    /**
     * The server's answer to a scan the device did not recognise, or null.
     * Short timeout: a hand is hovering over the counter. What it finds is
     * written to the device so the next scan of it is instant.
     */
    const scanFromServer = async (code) => {
        if (!navigator.onLine) return null;

        try {
            const { data } = await api.get('/products/search', {
                params: { vendor_id: vendorId, q: code },
                timeout: 3000,
            });

            if (!Array.isArray(data)) return null;

            try { await db.products.bulkPut(data); upsertSearchIndex(data); } catch { /* the next catalogue reload brings it */ }

            return scanFor({ query: code, results: data, burst: true });
        } catch {
            return null;
        }
    };

    const commit = async () => {
        const trimmed = query.trim();

        if (!trimmed) return;

        // Read before anything is awaited — by the time the network answers,
        // the rhythm that identified this as a machine is long past.
        const arrivedInABurst = burst.isBurst(Date.now());

        let list = results;

        // A scanner types its whole payload and hits Enter well inside the
        // moment this box waits before searching at all, so what is on screen
        // is still the answer to a half-typed barcode, or to nothing. Enter
        // therefore finishes the search it interrupted before judging it,
        // rather than reading a list that does not describe the box.
        //
        // This is the same search the debounce would have run, not a second
        // lookup path — so the server still gets asked, and a scan is priced
        // off today's catalogue rather than whatever the device cached at
        // login. Offline it is the Dexie read alone, and instant.
        if (settledRef.current !== trimmed) {
            clearTimeout(debounceRef.current);
            const fresh = await search(trimmed);

            // Overtaken by a newer search: the cashier kept typing, and what
            // they are looking at now is not this.
            if (fresh === null) return;

            list = fresh;
        }

        // More characters landed while the network was answering. Acting on
        // this Enter now would ring up a match for text the box no longer
        // contains.
        if (inputRef.current && inputRef.current.value.trim() !== trimmed) return;

        if (onScan) {
            const scanned = scanFor({ query: trimmed, results: list, burst: arrivedInABurst });

            // A row marked unavailable is not for sale: a scan of it goes on to
            // ask the server, which says why ("out of stock", "hidden"...).
            if (scanned && !scanned.unavailable) { takeScan(scanned); return; }

            // Shaped like a barcode, and nothing on the device carries it. The
            // device's copy is up to ten minutes old, so a barcode added in the
            // admin panel since — an alternative code, a crate's code, a new
            // product — is asked about once before the scan is called unknown.
            // Only on a miss: a scan the device knows never waits.
            if (looksLikeBarcode(trimmed)) {
                const fromServer = await scanFromServer(trimmed);

                if (inputRef.current && inputRef.current.value.trim() !== trimmed) return;

                if (fromServer) { takeScan(fromServer); return; }

                // Not on sale at this till. Say so — and why, when the shop
                // does have the code — and stop: falling through here would
                // offer a quantity of whatever product merely happened to
                // contain those digits somewhere in its name.
                const why = await whyNotSellable(trimmed);

                if (inputRef.current && inputRef.current.value.trim() !== trimmed) return;

                reportUnknownBarcode(trimmed, why);
                return;
            }
        }

        // Only ever adds the row that is highlighted on screen. See
        // lib/searchSelection for the two softer rules that were tried here
        // and what each of them rang up by mistake.
        const chosen = selectionForEnter({ results: list, activeIndex, autoHighlight, query: trimmed });

        if (chosen) pick(chosen);
    };

    const onKeyDown = (e) => {
        if (e.key === 'Escape') { setOpen(false); setQuery(''); setActiveIndex(-1); setScanMiss(''); }
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            if (open && results.length > 0) {
                // Steps from whatever is highlighted, not from whatever was
                // arrowed to. Otherwise the first ArrowDown on a list that is
                // already auto-highlighting row 0 moves the stored index from
                // -1 to 0 and appears to do nothing at all.
                setActiveIndex((prev) => {
                    const from = highlightIndexFor({ results, activeIndex: prev, autoHighlight, query });
                    return from < results.length - 1 ? from + 1 : from;
                });
            }
        }
        if (e.key === 'ArrowUp') {
            e.preventDefault();
            if (open && results.length > 0) {
                setActiveIndex((prev) => {
                    const from = highlightIndexFor({ results, activeIndex: prev, autoHighlight, query });
                    return from > 0 ? from - 1 : 0;
                });
            }
        }
        if (e.key === 'Enter') {
            e.preventDefault();
            commit();
        }
    };

    // Derived rather than stored, so the row the cashier can see highlighted
    // and the row Enter takes are the same row by construction — including in
    // the tick after the server's results replace the device's.
    const highlighted = highlightIndexFor({ results, activeIndex, autoHighlight, query });

    // The arrow keys move the highlight; the list follows it, so a row below
    // the fold is seen before Enter takes it.
    useEffect(() => {
        if (highlighted < 0) return;
        listRef.current?.children[highlighted]?.scrollIntoView?.({ block: 'nearest' });
    }, [highlighted]);

    return (
        <div className="relative flex-1" ref={rootRef}>
            <div className="flex items-center gap-2 bg-gray-50 dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl px-4 py-2.5 focus-within:ring-2 focus-within:ring-[#068B03] focus-within:border-[#068B03] transition-all">
                <svg className="w-4 h-4 text-gray-400 dark:text-gray-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2}
                        d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                </svg>
                <input
                    ref={inputRef}
                    type="text"
                    value={query}
                    onChange={onChange}
                    onKeyDown={onKeyDown}
                    onFocus={() => query.trim() && setOpen(true)}
                    aria-label="Search products"
                    placeholder="Scan barcode or search product...  [F3]"
                    autoFocus={autoFocus}
                    className="flex-1 bg-transparent text-sm outline-none placeholder-gray-400 dark:placeholder-gray-500 text-gray-800 dark:text-gray-100"
                />
            </div>

            {scanMiss && (
                <div role="status" className="absolute top-full left-0 right-0 mt-1 bg-white dark:bg-gray-900 border border-amber-200 dark:border-amber-700 rounded-xl shadow-lg z-50 px-4 py-3">
                    {scanMissWhy ? (
                        <p className="text-xs text-amber-700 dark:text-amber-400">
                            <span className="font-semibold">{scanMissWhy.name}</span> ({scanMiss}) can't be sold here: {scanMissWhy.reason}
                        </p>
                    ) : (
                        <p className="text-xs text-amber-700 dark:text-amber-400">No product for barcode {scanMiss}.</p>
                    )}
                </div>
            )}

            {open && results.length === 0 && query.trim() && (
                <div className="absolute top-full left-0 right-0 mt-1 bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 rounded-xl shadow-lg z-50 px-4 py-3">
                    <p className="text-xs text-gray-400 dark:text-gray-500">No product matches "{query.trim()}"{elsewhere?.q === query.trim() && elsewhere.here ? ` at ${elsewhere.here}` : ''}.</p>
                    {elsewhere?.q === query.trim() && (
                        <div role="status" className="mt-2 text-xs text-amber-700 dark:text-amber-400">
                            <p className="font-semibold">Found at another branch:</p>
                            <ul className="mt-1 space-y-0.5">
                                {elsewhere.products.map((p) => (
                                    <li key={p.id}>{p.name} — <span className="font-semibold">{p.branch}</span></li>
                                ))}
                            </ul>
                            <p className="mt-1">This till is signed in to {elsewhere.here ?? 'a different branch'}. To sell these, sign out and choose their branch — don't create the product again.</p>
                        </div>
                    )}
                </div>
            )}

            {open && results.length > 0 && (
                <div ref={listRef} className="absolute top-full left-0 right-0 mt-1 bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 rounded-xl shadow-lg z-50 max-h-72 overflow-y-auto">
                    {results.map((p, index) => (
                        <button
                            key={p.id}
                            type="button"
                            // A real click, not mousedown: on a touchscreen,
                            // mousedown fires as soon as a finger lands, so
                            // dragging the list to scroll added whatever
                            // happened to be under it. A click only lands
                            // when a tap starts and ends on the same row.
                            //
                            // The prevented mousedown stops the row stealing
                            // focus from the input on the way there — that
                            // blur mid-tap is what this used to be a mousedown
                            // handler to avoid.
                            onMouseDown={(e) => e.preventDefault()}
                            onClick={() => pick(p)}
                            aria-selected={highlighted === index}
                            aria-disabled={p.unavailable || undefined}
                            className={`w-full flex items-center gap-3 px-4 py-3 hover:bg-gray-50 dark:hover:bg-gray-800 text-left border-b border-gray-50 dark:border-gray-800 last:border-0 ${highlighted === index ? 'bg-gray-100 dark:bg-gray-800' : ''} ${p.unavailable ? 'opacity-50 cursor-not-allowed' : ''}`}
                        >
                            {p.image
                                ? <img src={p.image} className="w-10 h-10 rounded-lg object-cover shrink-0" />
                                : <div className="w-10 h-10 rounded-lg bg-gray-100 dark:bg-gray-800 shrink-0" />
                            }
                            <div className="flex-1 min-w-0">
                                <p className="text-sm font-medium text-gray-800 dark:text-gray-100 truncate">{p.name}</p>
                                <p className="text-xs text-gray-400 dark:text-gray-500">{p.sku ?? p.barcode ?? '—'}</p>
                            </div>
                            <div className="text-right shrink-0">
                                <p className="text-sm font-semibold text-gray-800 dark:text-gray-100">₦{Number(p.price).toLocaleString()}</p>
                                {p.unavailable ? (
                                    <p className="text-xs text-red-500">No longer available</p>
                                ) : (
                                    <p className={`text-xs ${p.is_low_stock ? 'text-orange-500' : 'text-gray-400 dark:text-gray-500'}`}>
                                        {formatQty(p.available_stock)} left
                                    </p>
                                )}
                                {p.reserved > 0 && (
                                    <p className="text-[11px] text-amber-600 dark:text-amber-400" title="Held by online order(s) not yet dispatched">
                                        {p.reserved} reserved online
                                    </p>
                                )}
                            </div>
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
});

export default SearchBar;
