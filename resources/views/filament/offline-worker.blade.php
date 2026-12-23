{{-- Every panel switches on the site's offline helper (public/sw.js): pages
     opened are saved, and with no network the saved copy opens with a bar
     saying so. Without this, someone who only ever uses a panel (never the
     till or the shop site) never had it.

     And it keeps itself up to date: every few minutes (and when the tab comes
     back into view) it asks which deploy is live (/app-version). After a
     deploy the page refreshes itself at a safe moment, never while someone
     is typing or has a pop-up open:
       - on the next page they open (a full load instead of the quick switch),
       - or, on a page where nothing was typed, when the tab is in the
         background or after 2 minutes with nobody using it. A page with
         something typed in it (a half-filled form) only ever waits for the
         next page they open, so nothing typed is lost. --}}
<script>
    (() => {
        if ('serviceWorker' in navigator && window.isSecureContext) {
            window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {}));
        }

        if (window.__appVersionWatch) return; // once per page, also across quick page switches
        window.__appVersionWatch = true;

        const running = @js(\App\Support\AppVersion::current());
        let pending = false;
        let lastUse = Date.now();
        // Something typed or chosen on this page: it may not be saved yet.
        let edited = false;
        ['keydown', 'pointerdown', 'input', 'wheel'].forEach((e) => window.addEventListener(e, () => { lastUse = Date.now(); }, true));
        ['input', 'change'].forEach((e) => window.addEventListener(e, () => { edited = true; }, true));
        document.addEventListener('livewire:navigated', () => { edited = false; });

        const typing = () => {
            const a = document.activeElement;
            return !! (a && (a.isContentEditable || a.matches('input:not([type=checkbox]):not([type=radio]), textarea, select')));
        };
        const popupOpen = () => [...document.querySelectorAll('[aria-modal="true"]')].some((m) => m.offsetParent !== null);
        const reload = () => { if (navigator.onLine && ! edited) window.location.reload(); };

        const check = async () => {
            if (pending || ! navigator.onLine) return;
            try {
                const r = await fetch('/app-version', { headers: { Accept: 'application/json' }, cache: 'no-store', credentials: 'same-origin' });
                if (! r.ok) return;
                const { v } = await r.json();
                if (v && v !== running) {
                    pending = true;
                    if (document.hidden) reload();
                }
            } catch (e) {}
        };

        // The next page they open: a full load, so the new version comes with it.
        document.addEventListener('livewire:navigate', (e) => {
            if (! pending || ! navigator.onLine) return;
            e.preventDefault();
            window.location.href = String(e.detail?.url ?? window.location.href);
        });

        document.addEventListener('visibilitychange', () => {
            if (document.hidden) { if (pending) reload(); } else { check(); }
        });
        window.addEventListener('online', check);

        setInterval(() => {
            if (pending && Date.now() - lastUse > 120000 && ! typing() && ! popupOpen()) reload();
        }, 15000);
        setInterval(check, 5 * 60 * 1000);
        setTimeout(check, 20000);
    })();
</script>
