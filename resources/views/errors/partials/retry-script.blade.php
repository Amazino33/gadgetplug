{{-- Auto-retry with backoff (20s, 40s, 60s, then every 60s) so a busy server
     isn't hammered. location.replace() always re-requests with GET, so a
     failed form POST is never re-submitted. Keep in sync with public/503.html. --}}
<script>
(function () {
    var key = 'gp-retry-' + location.pathname, n = 0;
    try { n = parseInt(sessionStorage.getItem(key) || '0', 10); sessionStorage.setItem(key, n + 1); } catch (e) {}
    var total = Math.min(20 * (n + 1), 60), left = total;
    var text = document.getElementById('retry-text'), bar = document.getElementById('retry-bar');
    function tick() {
        if (left <= 0) { text.textContent = 'Reconnecting…'; location.replace(location.href); return; }
        text.textContent = 'Trying again automatically in ' + left + 's';
        bar.style.width = ((total - left) / total * 100) + '%';
        left--; setTimeout(tick, 1000);
    }
    tick();
})();
</script>
