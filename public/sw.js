// The admin, shop (/plug) and staff panels are kept for offline too, as the
// storefront always was: every page opened is saved, and with no network the
// saved copy opens with a bar saying so. Saved pages are wiped at any login
// page (a logout, or someone else signing in on this device), except the
// till's own screen. CACHE_VERSION stays v3 on purpose: a new version would
// throw away every till's saved till screen at once.
// v3: receipts are built on the till with a QR drawn in the browser (see
// resources/js/pos/lib/receiptDocument.js); bump forces the new bundle onto tills.
// Bump this to force every installed till to throw away its cached copies on
// the next load. v1 held the POS shell cache-first forever (see the /pos rule
// below), so tills kept serving an old shell pointing at build assets that had
// long since been replaced — a front-end deploy could never actually reach a
// device that had already opened the POS once.
const CACHE_VERSION = 'v3';
const STATIC_CACHE  = `gp-static-${CACHE_VERSION}`;
const IMAGE_CACHE   = `gp-images-${CACHE_VERSION}`;
const PAGE_CACHE    = `gp-pages-${CACHE_VERSION}`;

// The most pages kept; the oldest go first.
const MAX_PAGES = 150;

// Assets pre-cached on install
const PRECACHE_URLS = [
    '/offline.html',
    '/android-chrome-192x192.png',
    '/android-chrome-512x512.png',
    '/apple-touch-icon.png',
];

// ── Install ──────────────────────────────────────────────────────────────────
self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(STATIC_CACHE)
            .then((cache) => cache.addAll(PRECACHE_URLS))
            .then(() => self.skipWaiting())
    );
});

// ── Activate — purge old caches ──────────────────────────────────────────────
// Only this worker's own (gp-…): anything else the site keeps in the
// browser's storage is left alone.
self.addEventListener('activate', (event) => {
    const KEEP = [STATIC_CACHE, IMAGE_CACHE, PAGE_CACHE];
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(
                keys.filter((k) => k.startsWith('gp-') && !KEEP.includes(k)).map((k) => caches.delete(k))
            ))
            .then(() => self.clients.claim())
    );
});

// ── Fetch strategy ───────────────────────────────────────────────────────────
self.addEventListener('fetch', (event) => {
    const { request } = event;
    const url = new URL(request.url);

    // Never intercept: API calls, Livewire's own calls, POST/non-GET, other sites.
    if (
        request.method !== 'GET' ||
        url.origin !== self.location.origin ||
        url.pathname.startsWith('/api/') ||
        url.pathname.startsWith('/livewire/')
    ) {
        return;
    }

    // A login page: someone signed out, or someone else is signing in on
    // this device. Nobody's saved screens may outlive that.
    if (isPage(request) && /\/login\/?$/.test(url.pathname)) {
        event.waitUntil(wipePages());
        event.respondWith(fetch(request).catch(() => caches.match('/offline.html')));
        return;
    }

    // Vite build assets — Cache-first (content-hashed filenames, safe forever)
    if (url.pathname.startsWith('/build/')) {
        event.respondWith(cacheFirst(request, STATIC_CACHE));
        return;
    }

    // Static files — Cache-first
    if (
        url.pathname.match(/\.(ico|png|jpg|jpeg|webp|svg|woff2?|ttf|otf)$/) &&
        !url.pathname.startsWith('/storage/')
    ) {
        event.respondWith(cacheFirst(request, IMAGE_CACHE));
        return;
    }

    // Product images from storage — Cache-first with long TTL
    if (url.pathname.startsWith('/storage/')) {
        event.respondWith(cacheFirst(request, IMAGE_CACHE));
        return;
    }

    // POS shell — Network-first, falling back to cache.
    //
    // This document names the hashed build assets, so caching it first meant a
    // till that had opened the POS once was pinned to that build for good: new
    // JS shipped, the shell never asked for it, and the cashier kept running
    // last month's code with no way to tell. Network-first keeps the till fully
    // offline-capable — the cached shell is still served the moment a fetch
    // fails — while letting a deploy actually land when there is a connection.
    // /pos is the till's old address, which now redirects to /sales-point.
    if (url.pathname.startsWith('/sales-point') || url.pathname.startsWith('/pos')) {
        event.respondWith(networkFirst(request, false));
        return;
    }

    // Every other page: the storefront, and the admin, shop (/plug) and staff
    // panels — the network first, the saved copy when offline. A
    // panel's quick page switch (Livewire "navigate", no full reload) is a
    // page too.
    if (isPage(request)) {
        event.respondWith(networkFirst(request, true));
        return;
    }
});

// ── Strategies ───────────────────────────────────────────────────────────────

/** A whole page: a normal navigation, or a Filament panel's in-place page switch. */
function isPage(request) {
    return request.mode === 'navigate' || request.headers.get('X-Livewire-Navigate') === '1';
}

async function cacheFirst(request, cacheName) {
    const cached = await caches.match(request);
    if (cached) return cached;

    try {
        const response = await fetch(request);
        if (response.ok) {
            const cache = await caches.open(cacheName);
            cache.put(request, response.clone());
        }
        return response;
    } catch {
        // For navigations, return offline page
        if (request.mode === 'navigate') {
            return caches.match('/offline.html');
        }
        return new Response('', { status: 408 });
    }
}

/**
 * The network first; offline, the copy saved the last time this page opened.
 * Pages are saved by address alone (a full load and a quick page switch share
 * one copy) and only when they are HTML (never a download). $banner: say on
 * the page that it is a saved copy (not on the till, which has its own).
 */
async function networkFirst(request, banner) {
    const key = request.url;

    try {
        const response = await fetch(request);

        // Sent to a login page: signed out. Saved screens go with it.
        if (response.redirected && /\/login\/?$/.test(new URL(response.url).pathname)) {
            await wipePages();
            return response;
        }

        const type = response.headers.get('Content-Type') || '';
        if (response.ok && isPage(request) && type.includes('text/html')) {
            const body = await response.clone().arrayBuffer();
            const headers = new Headers(response.headers);
            headers.set('X-Saved-At', new Date().toISOString());
            const cache = await caches.open(PAGE_CACHE);
            await cache.put(key, new Response(body, { status: 200, headers }));
            trim(PAGE_CACHE, MAX_PAGES);
        }
        return response;
    } catch {
        const cached = await caches.match(key) || await caches.match(request);
        if (cached) return banner ? withOfflineBar(cached) : cached;
        if (isPage(request)) {
            return caches.match('/offline.html');
        }
        return new Response('', { status: 408 });
    }
}

/** The saved copy, with a bar across the top saying it is one and from when. */
async function withOfflineBar(response) {
    try {
        const html = await response.text();
        const at = response.headers.get('X-Saved-At');
        const when = at ? new Date(at).toLocaleString([], { weekday: 'short', hour: 'numeric', minute: '2-digit' }) : 'earlier';
        const bar = '<div role="status" style="position:sticky;top:0;z-index:99999;background:#FEF3C7;color:#78350F;'
            + 'font:600 14px/1.4 system-ui,sans-serif;padding:10px 14px;text-align:center;border-bottom:1px solid #FCD34D">'
            + 'You\'re offline: this is the copy saved ' + when + '. Changes will not save until you\'re back online.</div>';
        const out = /<body[^>]*>/i.test(html) ? html.replace(/<body[^>]*>/i, (m) => m + bar) : bar + html;
        const headers = new Headers(response.headers);
        headers.delete('Content-Length');
        return new Response(out, { status: 200, headers });
    } catch {
        return response;
    }
}

/** Every saved page but the till's own screen (it must still open offline). */
async function wipePages() {
    const cache = await caches.open(PAGE_CACHE);
    const keys = await cache.keys();
    await Promise.all(keys
        .filter((req) => !/^\/(sales-point|pos)(\/|$)/.test(new URL(req.url).pathname))
        .map((req) => cache.delete(req)));
}

async function trim(cacheName, max) {
    const cache = await caches.open(cacheName);
    // Oldest first, never the till's own screen.
    const keys = (await cache.keys()).filter((req) => !/^\/(sales-point|pos)(\/|$)/.test(new URL(req.url).pathname));
    for (let i = 0; i < keys.length - max; i++) await cache.delete(keys[i]);
}
