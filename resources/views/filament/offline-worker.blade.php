{{-- Every panel switches on the site's offline helper (public/sw.js): pages
     opened are saved, and with no network the saved copy opens with a bar
     saying so. Without this, someone who only ever uses a panel (never the
     till or the shop site) never had it. --}}
<script>
    if ('serviceWorker' in navigator && window.isSecureContext) {
        window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {}));
    }
</script>
