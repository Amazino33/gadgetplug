/**
 * All Products (admin panel), in the browser.
 *
 * The same idea as the vendor Products list (products-list.js): the page
 * opens with its first rows, every vendor's products then arrive in the
 * background (AdminProductCatalogueController) and are kept in IndexedDB, so
 * the next visit shows everything at once. From then on the tiles, filters,
 * search, sorting and paging touch no server. Every five minutes while the
 * tab is in front, on coming back to it, and after a photo or name is saved
 * here, it asks whether anything changed.
 *
 * The row buttons open the page's own Filament actions (Manage images,
 * Online name & SEO) by product id, so their checks are unchanged.
 *
 * Loaded from <head> on All Products only (AdminPanelProvider), so the
 * alpine:init listener is in place before Livewire starts Alpine.
 */

const DB_NAME = 'BizacAdminProducts';
const STORE = 'catalogue';
// Each check boots the whole app on the server; on shared hosting a check a
// minute from every open tab helped use up the account's CPU (503s).
const REFRESH_MS = 5 * 60_000;
const RECHECK_ON_RETURN_MS = 60_000;

const cache = {
    open() {
        return new Promise((resolve, reject) => {
            const req = indexedDB.open(DB_NAME, 1);
            req.onupgradeneeded = () => req.result.createObjectStore(STORE);
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => reject(req.error);
        });
    },
    async get(key) {
        try {
            const db = await this.open();
            return await new Promise((resolve) => {
                const q = db.transaction(STORE).objectStore(STORE).get(key);
                q.onsuccess = () => resolve(q.result ?? null);
                q.onerror = () => resolve(null);
            });
        } catch {
            return null;
        }
    },
    async put(key, value) {
        try {
            const db = await this.open();
            db.transaction(STORE, 'readwrite').objectStore(STORE).put(value, key);
        } catch { /* private window, storage full: no cache this time */ }
    },
};

const MONEY = new Intl.NumberFormat('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const COUNT = new Intl.NumberFormat('en-NG');
const money = (n) => '₦' + MONEY.format(Number(n ?? 0));
const count = (n) => COUNT.format(Number(n ?? 0));
const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

const ICON = {
    photo: 'm2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z',
    tag: 'M9.568 3H5.25A2.25 2.25 0 0 0 3 5.25v4.318c0 .597.237 1.17.659 1.591l9.581 9.581c.699.699 1.78.872 2.607.33a18.095 18.095 0 0 0 5.223-5.223c.542-.827.369-1.908-.33-2.607L11.16 3.66A2.25 2.25 0 0 0 9.568 3Z M6 6h.008v.008H6V6Z',
    percent: 'm8.99 14.993 6-6m6 3.001c0 1.268-.63 2.39-1.593 3.069a3.746 3.746 0 0 1-1.043 3.296 3.745 3.745 0 0 1-3.296 1.043 3.745 3.745 0 0 1-3.068 1.593c-1.268 0-2.39-.63-3.068-1.593a3.745 3.745 0 0 1-3.296-1.043 3.746 3.746 0 0 1-1.043-3.297 3.746 3.746 0 0 1-1.593-3.068c0-1.268.63-2.39 1.593-3.068a3.746 3.746 0 0 1 1.043-3.297 3.745 3.745 0 0 1 3.296-1.042 3.745 3.745 0 0 1 3.068-1.594c1.268 0 2.39.63 3.068 1.593a3.745 3.745 0 0 1 3.296 1.043 3.746 3.746 0 0 1 1.043 3.297 3.746 3.746 0 0 1 1.593 3.068ZM9.74 9.743h.008v.007H9.74v-.007Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm4.125 4.5h.008v.008h-.008v-.008Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z',
    link: 'M13.19 8.688a4.5 4.5 0 0 1 1.242 7.244l-4.5 4.5a4.5 4.5 0 0 1-6.364-6.364l1.757-1.757m13.35-.622 1.757-1.757a4.5 4.5 0 0 0-6.364-6.364l-4.5 4.5a4.5 4.5 0 0 0 1.242 7.244',
    check: 'M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z',
    x: 'm9.75 9.75 4.5 4.5m0-4.5-4.5 4.5M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z',
};
const icon = (name, cls) => `<svg class="${cls}" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="${ICON[name]}"/></svg>`;
const SPIN = '<svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"/><path d="M22 12a10 10 0 0 1-10 10" stroke="currentColor" stroke-width="3"/></svg>';
const TH = 'px-4 py-3 text-xs font-semibold uppercase tracking-wider text-gray-500';
const BTN = 'inline-flex items-center gap-1 rounded-lg px-2.5 py-1.5 text-xs font-semibold text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 disabled:opacity-50 dark:text-gray-200 dark:ring-gray-700 dark:hover:bg-white/5';

export const OPTIONAL_COLUMNS = {
    online_name: 'Online name',
    vendor: 'Vendor',
    category: 'Category',
    brand: 'Brand',
    vendorlink: 'VendorLink',
    added: 'Added',
    overrides: 'Commission & discount',
};
const DEFAULT_COLUMNS = ['online_name'];

export const SORTS = {
    vendor: 'Vendor A–Z (grouped)',
    name: 'Name A–Z',
    name_desc: 'Name Z–A',
    newest: 'Newest first',
    oldest: 'Oldest first',
    photos: 'Fewest photos first',
    photos_desc: 'Most photos first',
    price_desc: 'Price: high to low',
    price: 'Price: low to high',
};

export const PAGE_SIZES = [25, 50, 100, 200];

/** The tiles: what each counts, and the filter it applies when tapped. */
export const TILES = {
    total:       { group: 'photos', label: 'All products', test: () => true },
    has_photo:   { group: 'photos', label: 'With photos', tone: 'green', test: (r) => r.photos > 0 },
    no_photo:    { group: 'photos', label: 'No photo', tone: 'red', test: (r) => r.photos === 0 },
    one_photo:   { group: 'photos', label: 'Only 1 photo', tone: 'amber', test: (r) => r.photos === 1 },
    online:      { group: 'online', label: 'Online now', tone: 'green', test: (r) => r.online },
    offline:     { group: 'online', label: 'Not online', tone: 'red', test: (r) => !r.online },
    // A resold listing shows its supplier's name, so it has none of its own to fill in.
    no_online_name: { group: 'online', label: 'No online name', tone: 'amber', test: (r) => !r.online_name && !r.source },
    hidden:      { group: 'online', label: 'Hidden by shop', test: (r) => !r.show_online },
    own:         { group: 'links', label: 'Own stock', test: (r) => !r.source && r.resellers === 0 },
    supplier:    { group: 'links', label: 'Supplier products', tone: 'green', test: (r) => r.resellers > 0 },
    linked:      { group: 'links', label: 'Resold listings', test: (r) => Boolean(r.source) },
};

/** Turn the compact rows into objects once, with the text a search matches. */
export function hydrate(columns, rows, vendors = {}) {
    const at = Object.fromEntries(columns.map((c, i) => [c, i]));
    return rows.map((r) => {
        const o = {};
        for (const c of columns) o[c] = r[at[c]];
        // Built here rather than sent: it was a third of the download.
        o.search = [o.name, o.online_name, o.brand, o.sku, o.barcode, vendors[o.vendor]].filter(Boolean).join(' ').toLowerCase();
        // Frozen: Alpine leaves it unwrapped, which keeps a page of rows fast.
        return Object.freeze(o);
    });
}

/** Every word typed must be in the product's text, in any order; "#123" finds product 123. */
export function matchesSearch(row, words) {
    for (const w of words) {
        if (/^#\d+$/.test(w)) { if (row.id !== Number(w.slice(1))) return false; continue; }
        if (!row.search.includes(w)) return false;
    }
    return true;
}

/** The rows the filters (not the tile) let through: vendor, category, status, search, one product. */
export function baseFilter(rows, { vendor, category, status, search, focus }) {
    const words = String(search ?? '').toLowerCase().split(/\s+/).filter(Boolean);
    return rows.filter((r) => {
        if (focus && r.id !== Number(focus)) return false;
        if (vendor && String(r.vendor) !== String(vendor)) return false;
        if (category === 'none' ? r.category : (category && String(r.category) !== String(category))) return false;
        if (status && !(r.status === status || (status === 'published' && r.status === 'expired'))) return false;
        return words.length === 0 || matchesSearch(r, words);
    });
}

// One collator for every comparison: localeCompare builds one per call, which
// made sorting 20,000 rows take seconds.
const COLLATOR = new Intl.Collator('en', { sensitivity: 'base', numeric: true });

export function sortRows(rows, sort, vendorNames) {
    const name = (a, b) => COLLATOR.compare(a.name, b.name);
    // Vendors ranked by name once, so the vendor sort compares numbers.
    const rank = {};
    if (sort === 'vendor') {
        Object.keys(vendorNames).sort((a, b) => COLLATOR.compare(vendorNames[a], vendorNames[b]) || a - b).forEach((id, i) => { rank[id] = i; });
    }
    const by = {
        vendor:      (a, b) => (rank[a.vendor] ?? 1e9) - (rank[b.vendor] ?? 1e9) || a.vendor - b.vendor || name(a, b),
        name,
        name_desc:   (a, b) => name(b, a),
        newest:      (a, b) => b.id - a.id,
        oldest:      (a, b) => a.id - b.id,
        photos:      (a, b) => a.photos - b.photos || name(a, b),
        photos_desc: (a, b) => b.photos - a.photos || name(a, b),
        price:       (a, b) => a.price - b.price,
        price_desc:  (a, b) => b.price - a.price,
    }[sort] ?? name;
    return rows.slice().sort(by);
}

function registerAdminProductsList() {
    window.Alpine.data('adminProductsList', (cfg) => {
    // Outside Alpine's reactivity: thousands of reactive rows would slow every filter.
    let all = [];
    let matching = [];
    let sorted = null;   // all, in the current sort order (filtering keeps the order)
    let sortedBy = null;

    return {
        cfg,
        allCount: 0,
        matchCount: 0,
        loaded: false,
        loading: false,
        checkedAt: 0,
        failed: false,
        version: null,
        vendors: cfg.initial.vendors ?? {},
        categories: cfg.initial.categories ?? {},
        vendorCounts: {},
        vendorQuery: '',
        vendorOpen: false,

        display: 'table',
        search: '',
        vendor: '',
        category: '',
        status: '',
        tile: null,
        focus: null,          // one product, from "Open supplier product"
        sort: 'vendor',
        perPage: 50,
        page: 1,
        columns: [...DEFAULT_COLUMNS],
        columnsOpen: false,
        narrow: window.matchMedia?.('(max-width: 767px)').matches ?? false,

        pageRows: [],
        tiles: {},
        busy: null,           // the row button opening its pop-up

        sorts: SORTS,
        pageSizes: PAGE_SIZES,
        optionalColumns: OPTIONAL_COLUMNS,

        init() {
            this.restoreView();
            all = hydrate(cfg.columns, cfg.initial.rows ?? [], this.vendors);
            sorted = null;
            this.recompute();

            this.loadCached().then(() => this.refresh());
            this.timer = setInterval(() => this.refresh(), REFRESH_MS);
            // Back to the tab after a while: catch up then rather than wait.
            this.onVisible = () => {
                if (document.visibilityState === 'visible' && Date.now() - this.checkedAt > RECHECK_ON_RETURN_MS) this.refresh();
            };
            document.addEventListener('visibilitychange', this.onVisible);

            for (const key of ['search', 'vendor', 'category', 'status', 'tile', 'focus', 'sort', 'perPage']) {
                this.$watch(key, () => { this.page = 1; this.recompute(); this.saveView(); });
            }
            this.$watch('page', () => { this.slicePage(); this.$root.scrollIntoView?.({ block: 'start', behavior: 'smooth' }); });
            window.matchMedia?.('(max-width: 767px)').addEventListener?.('change', (e) => { this.narrow = e.matches; });
            this.$watch('display', () => { this.saveView(); this.drawRows(); });
            this.$watch('columns', () => { this.saveView(); this.drawRows(); });
            this.$watch('narrow', () => this.drawRows());
            this.$watch('busy', () => this.drawRows());
            this.$nextTick(() => this.drawRows());
        },

        destroy() {
            clearInterval(this.timer);
            document.removeEventListener('visibilitychange', this.onVisible);
        },

        // ── Loading ──────────────────────────────────────────────────────

        async loadCached() {
            const hit = await cache.get(cfg.storageKey);
            if (hit?.rows && hit.columns) this.take(hit);
        },

        /** Skipped while the tab is in the background (a forgotten tab used to ask all day). */
        async refresh(force = false) {
            if (this.loading) return;
            if (!force && this.loaded && document.visibilityState === 'hidden') return;
            this.loading = true;
            this.checkedAt = Date.now();
            try {
                const url = new URL(cfg.catalogueUrl, window.location.origin);
                if (this.loaded && this.version) url.searchParams.set('v', this.version);
                const res = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!res.ok) throw new Error(String(res.status));
                const data = await res.json();
                if (!data.same) {
                    this.take(data);
                    cache.put(cfg.storageKey, data);
                }
                this.failed = false;
            } catch {
                this.failed = !this.loaded;
            } finally {
                this.loading = false;
            }
        },

        take(data) {
            this.vendors = data.vendors ?? this.vendors;
            all = hydrate(data.columns, data.rows, this.vendors);
            sorted = null;
            this.categories = data.categories ?? this.categories;
            this.version = data.v;
            this.loaded = true;
            this.recompute();
        },

        async refreshNow() {
            this.loading = false;
            await this.refresh(true);
        },

        // ── The view ─────────────────────────────────────────────────────

        recompute() {
            if (!sorted || sortedBy !== this.sort) {
                sorted = sortRows(all, this.sort, this.vendors);
                sortedBy = this.sort;
            }
            const f = { vendor: this.vendor, category: this.category, status: this.status, search: this.search, focus: this.focus };
            const base = baseFilter(sorted, f);

            const tiles = {};
            for (const [key, t] of Object.entries(TILES)) tiles[key] = { ...t, count: 0 };
            for (const r of base) for (const key in tiles) if (tiles[key].test(r)) tiles[key].count++;
            this.tiles = tiles;

            // Per-vendor counts for the vendor picker: everything but the vendor filter.
            const vc = {};
            const others = this.vendor ? baseFilter(sorted, { ...f, vendor: '' }) : base;
            for (const r of others) vc[r.vendor] = (vc[r.vendor] ?? 0) + 1;
            this.vendorCounts = vc;

            const test = this.tile ? TILES[this.tile]?.test : null;
            matching = test ? base.filter(test) : base;
            this.allCount = all.length;
            this.matchCount = matching.length;
            this.slicePage();
            this.syncUrl();
        },

        slicePage() {
            if (this.page > this.pages) this.page = this.pages;
            const start = (this.page - 1) * this.perPage;
            this.pageRows = matching.slice(start, start + this.perPage);
            this.drawRows();
        },

        get pages() { return Math.max(1, Math.ceil(this.matchCount / this.perPage)); },
        get total() { return this.loaded ? this.allCount : (cfg.initial.total ?? this.allCount); },

        /** A filter set before the whole list is here would cover only the first page: wait. */
        get waitingForAll() {
            return !this.loaded && Boolean(this.filtered || this.sort !== 'vendor' || this.page > 1);
        },

        get filtered() {
            return Boolean(this.search || this.vendor || this.category || this.status || this.tile || this.focus);
        },

        /** Vendors for the picker: those with products, matching what is typed, busiest first when searching. */
        get vendorOptions() {
            const q = this.vendorQuery.trim().toLowerCase();
            return Object.entries(this.vendors)
                .filter(([id, name]) => (this.vendorCounts[id] ?? 0) > 0 || String(id) === String(this.vendor))
                .filter(([, name]) => !q || name.toLowerCase().includes(q))
                .map(([id, name]) => ({ id, name, n: this.vendorCounts[id] ?? 0 }));
        },

        get vendorLabel() {
            return this.vendor ? (this.vendors[this.vendor] ?? 'Vendor #' + this.vendor) : 'All vendors';
        },

        pickVendor(id) {
            this.vendor = id ? String(id) : '';
            this.vendorOpen = false;
            this.vendorQuery = '';
        },

        pickTile(key) {
            this.tile = key === 'total' || this.tile === key ? null : key;
        },

        clearFilters() {
            this.search = '';
            this.vendor = '';
            this.category = '';
            this.status = '';
            this.tile = null;
            this.focus = null;
        },

        toggleColumn(key) {
            this.columns = this.columns.includes(key) ? this.columns.filter((c) => c !== key) : [...this.columns, key];
        },

        has(column) {
            if (column === 'overrides' && !cfg.can.commission) return false;
            return this.columns.includes(column);
        },

        restoreView() {
            let saved = {};
            try { saved = JSON.parse(localStorage.getItem(cfg.storageKey + '.view') || '{}'); } catch { /* none */ }
            const q = new URLSearchParams(window.location.search);
            const pick = (k) => (q.has(k) ? q.get(k) || '' : saved[k] || '');

            this.display = pick('display') || 'table';
            this.search = pick('search');
            this.vendor = pick('vendor');
            this.category = pick('category');
            this.status = pick('status');
            this.tile = TILES[q.get('tile') ?? saved.tile] ? (q.get('tile') ?? saved.tile) : null;
            // The old table's "Open supplier product" link: ?tableFilters[product][id]=123.
            this.focus = q.get('product') || q.get('tableFilters[product][id]') || null;
            this.sort = SORTS[saved.sort] ? saved.sort : 'vendor';
            this.perPage = PAGE_SIZES.includes(saved.perPage) ? saved.perPage : 50;
            this.columns = Array.isArray(saved.columns) ? saved.columns.filter((c) => OPTIONAL_COLUMNS[c]) : [...DEFAULT_COLUMNS];
        },

        saveView() {
            try {
                localStorage.setItem(cfg.storageKey + '.view', JSON.stringify({
                    display: this.display, search: this.search, vendor: this.vendor, category: this.category,
                    status: this.status, tile: this.tile, sort: this.sort, perPage: this.perPage, columns: this.columns,
                }));
            } catch { /* private window */ }
        },

        /** Keep the address shareable: the same view opens from a copied link. */
        syncUrl() {
            const url = new URL(window.location.href);
            const set = (k, v) => (v ? url.searchParams.set(k, v) : url.searchParams.delete(k));
            url.searchParams.delete('tableFilters[product][id]');
            set('display', this.display === 'table' ? '' : this.display);
            set('search', this.search);
            set('vendor', this.vendor);
            set('category', this.category);
            set('status', this.status);
            set('tile', this.tile);
            set('product', this.focus);
            window.history.replaceState(window.history.state, '', url);
        },

        // ── Row buttons ──────────────────────────────────────────────────

        /** Opens the page's own Filament action for this product. */
        async open(action, id) {
            if (this.busy) return;
            this.busy = action + '-' + id;
            try {
                await this.$wire.mountAction(action, {}, { table: true, recordKey: String(id) });
            } finally {
                this.busy = null;
            }
        },

        onRowsClick(e) {
            const btn = e.target.closest('[data-action]');
            if (btn) { e.preventDefault(); this.open(btn.dataset.action, Number(btn.dataset.id)); return; }
            const src = e.target.closest('[data-focus]');
            if (src) { e.preventDefault(); this.clearFilters(); this.focus = src.dataset.focus; return; }
            const v = e.target.closest('[data-vendor]');
            if (v) { e.preventDefault(); this.pickVendor(v.dataset.vendor); }
        },

        // ── Drawing the rows (one innerHTML per page: Alpine per cell was slow) ──

        drawRows() {
            const el = this.$refs.rows;
            if (!el) return;
            const rows = this.pageRows;
            if (rows.length === 0) { el.innerHTML = ''; return; }
            if (this.display === 'grid') el.innerHTML = this.gridHtml(rows);
            else if (this.narrow) el.innerHTML = this.cardsHtml(rows);
            else el.innerHTML = this.tableHtml(rows);
        },

        thumb(r, size) {
            return r.photo
                ? `<img src="${esc(r.photo)}" alt="" loading="lazy" decoding="async" class="h-full w-full object-cover">`
                : icon('photo', `${size} text-gray-300 dark:text-gray-600`);
        },

        /** The photo box: tapping it opens Manage images where that is allowed. */
        photoBox(r, cls, size) {
            const inner = this.thumb(r, size);
            if (cfg.can.photos && !r.source) {
                return `<button type="button" data-action="manageImages" data-id="${r.id}" title="Manage images" aria-label="Manage images for ${esc(r.name)}" class="${cls} cursor-pointer hover:ring-2 hover:ring-primary-500">${inner}</button>`;
            }
            return `<div class="${cls}">${inner}</div>`;
        },

        photosBadge(r) {
            const tone = r.photos === 0 ? 'bg-red-50 text-red-700 ring-red-600/20 dark:bg-red-500/10 dark:text-red-400'
                : r.photos === 1 ? 'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-400'
                : 'bg-gray-50 text-gray-600 ring-gray-500/20 dark:bg-white/5 dark:text-gray-300';
            const label = r.photos === 0 ? 'No photo' : r.photos === 1 ? '1 photo' : `${r.photos} photos`;
            return `<span class="inline-flex whitespace-nowrap rounded-md px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset ${tone}">${label}</span>`;
        },

        onlineHtml(r) {
            if (r.online) return `<span class="inline-flex items-center gap-1 whitespace-nowrap text-xs font-medium text-emerald-600 dark:text-emerald-400">${icon('check', 'h-4 w-4')}Online</span>`;
            return `<span title="${esc(this.offlineWhy(r))}" class="inline-flex items-center gap-1 whitespace-nowrap text-xs font-medium text-gray-400">${icon('x', 'h-4 w-4')}Offline</span>`;
        },

        /** Why a product is not on the storefront, in the order a person would fix it. */
        offlineWhy(r) {
            if (r.status !== 'published') return 'Not published (' + this.label(r.status) + ')';
            if (!r.show_online) return 'The shop hid it from online';
            if (r.photos === 0) return 'No photo';
            return r.source ? 'The shop does not sell online, or the listing has no photo of its own' : 'The shop does not sell online';
        },

        linkHtml(r) {
            if (r.source) {
                return `<span class="text-xs text-sky-700 dark:text-sky-400">Reseller of ${esc(r.supplier)}</span>`
                    + `<br><a href="#" data-focus="${r.source}" class="text-xs font-semibold text-primary-600 hover:underline">Open supplier product</a>`;
            }
            if (r.resellers > 0) return `<span class="text-xs text-gray-600 dark:text-gray-300">Supplier — ${r.resellers} reseller ${r.resellers === 1 ? 'listing' : 'listings'}</span>`;
            return '<span class="text-gray-400">—</span>';
        },

        buttons(r, extra = '') {
            const b = [];
            const spin = (a) => this.busy === a + '-' + r.id;
            if (!r.source && cfg.can.photos) {
                b.push(`<button type="button" data-action="manageImages" data-id="${r.id}" ${this.busy ? 'disabled' : ''} class="${BTN} ${extra}">${spin('manageImages') ? SPIN : icon('photo', 'h-4 w-4')}Photos</button>`);
            }
            if (!r.source && cfg.can.onlineName) {
                b.push(`<button type="button" data-action="editOnlineName" data-id="${r.id}" ${this.busy ? 'disabled' : ''} class="${BTN} ${extra}">${spin('editOnlineName') ? SPIN : icon('tag', 'h-4 w-4')}Name</button>`);
            }
            if (cfg.can.commission) {
                b.push(`<a href="${esc(cfg.editUrl.replace('__ID__', r.id))}" title="Commission and discount" class="${BTN} ${extra}">${icon('percent', 'h-4 w-4')}<span class="sr-only">Commission</span></a>`);
            }
            return b.join('');
        },

        sub(r, withVendor) {
            const parts = [r.brand, this.categories[r.category]];
            if (withVendor) parts.push(this.vendors[r.vendor]);
            return parts.filter(Boolean).join(' · ');
        },

        tableHtml(rows) {
            const c = {
                online_name: this.has('online_name'), vendor: this.has('vendor'), category: this.has('category'),
                brand: this.has('brand'), vendorlink: this.has('vendorlink'), added: this.has('added'), overrides: this.has('overrides'),
            };
            const grouped = this.sort === 'vendor';
            const head = [
                `<th class="${TH}">Product</th>`,
                c.online_name ? `<th class="${TH}">Online name</th>` : '',
                c.vendor ? `<th class="${TH}">Vendor</th>` : '',
                c.category ? `<th class="${TH}">Category</th>` : '',
                c.brand ? `<th class="${TH}">Brand</th>` : '',
                `<th class="${TH} text-right">Price</th>`,
                `<th class="${TH} text-center">Photos</th>`,
                c.vendorlink ? `<th class="${TH}">VendorLink</th>` : '',
                `<th class="${TH}">Online</th>`,
                c.added ? `<th class="${TH}">Added</th>` : '',
                c.overrides ? `<th class="${TH} text-right">Rate / discount</th>` : '',
                '<th class="px-4 py-3"></th>',
            ].join('');
            // Sized so the default columns fit a laptop screen beside the sidebar.
            const widths = [null, c.online_name && 170, c.vendor && 150, c.category && 130, c.brand && 110, 110, 92,
                c.vendorlink && 160, 104, c.added && 104, c.overrides && 120, 196].filter((w) => w !== false && w !== undefined);
            const span = widths.length;
            const cell = 'px-4 py-3 text-xs text-gray-600 dark:text-gray-300';

            let lastVendor = null;
            const body = rows.map((r) => {
                let group = '';
                if (grouped && r.vendor !== lastVendor) {
                    lastVendor = r.vendor;
                    const n = this.groupCount(r.vendor);
                    group = `<tr class="bg-gray-50 dark:bg-white/5"><td colspan="${span}" class="px-4 py-2 text-sm">`
                        + `<a href="#" data-vendor="${r.vendor}" class="font-semibold text-gray-900 hover:underline dark:text-white">${esc(this.vendors[r.vendor] ?? 'Vendor #' + r.vendor)}</a>`
                        + `<span class="ml-2 text-xs text-gray-500">${count(n)} ${n === 1 ? 'product' : 'products'}</span></td></tr>`;
                }
                const pct = (v) => (v === null ? '—' : v.toFixed(2) + '%');
                return group + '<tr class="transition-colors hover:bg-gray-50 dark:hover:bg-white/5">'
                    + '<td class="px-4 py-3"><div class="flex items-center gap-3">'
                    + this.photoBox(r, 'flex h-11 w-11 shrink-0 items-center justify-center overflow-hidden rounded-lg border border-gray-200 bg-gray-100 dark:border-white/10 dark:bg-gray-800', 'h-5 w-5')
                    + `<div class="min-w-0"><p title="${esc(r.name)}" class="truncate text-sm font-semibold text-gray-900 dark:text-white">${esc(r.name)}</p>`
                    + `<p class="truncate text-xs text-gray-500 dark:text-gray-400">${esc(this.sub(r, !grouped && !c.vendor) || '—')}</p>`
                    + (!c.vendorlink && (r.source || r.resellers > 0) ? `<p class="truncate leading-tight">${this.linkHtml(r).replace('<br>', ' · ')}</p>` : '')
                    + '</div></div></td>'
                    + (c.online_name ? `<td class="${cell}"><span class="line-clamp-2">${r.online_name ? esc(r.online_name) : (r.source ? '<span class="text-gray-400">Supplier\'s</span>' : '<span class="text-amber-600 dark:text-amber-400">None yet</span>')}</span></td>` : '')
                    + (c.vendor ? `<td class="${cell}"><a href="#" data-vendor="${r.vendor}" class="hover:underline">${esc(this.vendors[r.vendor] ?? '—')}</a></td>` : '')
                    + (c.category ? `<td class="${cell}">${esc(this.categories[r.category] || '—')}</td>` : '')
                    + (c.brand ? `<td class="${cell}">${esc(r.brand || '—')}</td>` : '')
                    + `<td class="whitespace-nowrap px-4 py-3 text-right text-sm font-semibold text-gray-900 dark:text-white">${esc(money(r.price))}</td>`
                    + `<td class="px-4 py-3 text-center">${this.photosBadge(r)}</td>`
                    + (c.vendorlink ? `<td class="px-4 py-3 leading-tight">${this.linkHtml(r)}</td>` : '')
                    + `<td class="px-4 py-3">${this.onlineHtml(r)}</td>`
                    + (c.added ? `<td class="${cell} whitespace-nowrap">${esc(this.when(r.created))}</td>` : '')
                    + (c.overrides ? `<td class="${cell} whitespace-nowrap text-right">${pct(r.commission)} / ${pct(r.discount)}</td>` : '')
                    + `<td class="px-4 py-3"><div class="flex items-center justify-end gap-1.5">${this.buttons(r)}</div></td>`
                    + '</tr>';
            }).join('');

            const cols = widths.map((w) => `<col style="width:${w === null ? 'auto' : w + 'px'}">`).join('');
            const min = widths.reduce((sum, w) => sum + (w ?? 220), 0);
            return '<div class="overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">'
                + `<table class="w-full text-left" style="table-layout:fixed;min-width:${min}px"><colgroup>${cols}</colgroup>`
                + `<thead><tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-gray-800">${head}</tr></thead>`
                + `<tbody data-list-body class="divide-y divide-gray-100 dark:divide-white/5">${body}</tbody></table></div>`;
        },

        /** How many matching products this vendor has (for its group heading). */
        groupCount(vendorId) {
            let n = 0;
            for (const r of matching) if (r.vendor === vendorId) n++;
            return n;
        },

        gridHtml(rows) {
            const cards = rows.map((r) => '<div class="flex flex-col overflow-hidden rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">'
                + this.photoBox(r, 'relative flex aspect-square w-full items-center justify-center overflow-hidden bg-gray-100 dark:bg-gray-800', 'h-10 w-10')
                + '<div class="flex flex-1 flex-col gap-1 p-3">'
                + `<p class="line-clamp-2 text-sm font-semibold text-gray-900 dark:text-white">${esc(r.name)}</p>`
                + (r.online_name ? `<p class="line-clamp-1 text-xs text-gray-500">Online: ${esc(r.online_name)}</p>` : '')
                + `<a href="#" data-vendor="${r.vendor}" class="truncate text-xs text-gray-500 hover:underline">${esc(this.vendors[r.vendor] ?? '')}</a>`
                + `<div class="mt-auto flex flex-wrap items-center justify-between gap-1 pt-2"><span class="text-sm font-bold text-gray-900 dark:text-white">${esc(money(r.price))}</span>${this.photosBadge(r)}</div>`
                + `<div class="pt-1">${this.onlineHtml(r)}</div>`
                + `<div class="flex flex-wrap gap-1 pt-1 empty:hidden">${this.buttons(r)}</div>`
                + (r.source ? `<div class="pt-1 leading-tight">${this.linkHtml(r)}</div>` : '')
                + '</div></div>').join('');
            return `<div data-list-body class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 2xl:grid-cols-6">${cards}</div>`;
        },

        cardsHtml(rows) {
            const cards = rows.map((r) => '<div class="rounded-xl border border-gray-200 bg-white p-3 dark:border-white/10 dark:bg-gray-900"><div class="flex gap-3">'
                + this.photoBox(r, 'flex h-16 w-16 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-gray-100 dark:bg-gray-800', 'h-6 w-6')
                + `<div class="min-w-0 flex-1"><p class="line-clamp-2 text-sm font-semibold text-gray-900 dark:text-white">${esc(r.name)}</p>`
                + `<p class="truncate text-xs text-gray-500">${esc(this.vendors[r.vendor] ?? '')}${r.online_name ? ' · Online: ' + esc(r.online_name) : ''}</p>`
                + `<div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1"><span class="text-sm font-bold text-gray-900 dark:text-white">${esc(money(r.price))}</span>${this.photosBadge(r)}${this.onlineHtml(r)}</div></div></div>`
                + (r.source ? `<div class="mt-2 leading-tight">${this.linkHtml(r)}</div>` : '')
                + `<div class="mt-2 flex gap-2 empty:hidden">${this.buttons(r, 'flex-1 justify-center py-2')}</div>`
                + '</div>').join('');
            return `<div data-list-body class="space-y-3">${cards}</div>`;
        },

        // ── Formatting ───────────────────────────────────────────────────

        count,

        label(status) {
            return status ? status.charAt(0).toUpperCase() + status.slice(1) : '';
        },

        when(ts) {
            if (!ts) return '—';
            return new Date(ts * 1000).toLocaleDateString('en-NG', { day: 'numeric', month: 'short', year: 'numeric' });
        },

        get rangeText() {
            if (this.matchCount === 0) return 'No products';
            const start = (this.page - 1) * this.perPage + 1;
            const end = Math.min(this.matchCount, this.page * this.perPage);
            return `${count(start)}–${count(end)} of ${count(this.matchCount)}`;
        },

        get pageList() {
            const last = this.pages;
            const set = new Set([1, last, this.page - 2, this.page - 1, this.page, this.page + 1, this.page + 2].filter((p) => p >= 1 && p <= last));
            const list = [...set].sort((a, b) => a - b);
            const out = [];
            list.forEach((p, i) => { if (i && p - list[i - 1] > 1) out.push('…' + p); out.push(p); });
            return out;
        },
    };
    });
}

if (typeof window !== 'undefined') {
    if (window.Alpine) registerAdminProductsList();
    else document.addEventListener('alpine:init', registerAdminProductsList);
}
