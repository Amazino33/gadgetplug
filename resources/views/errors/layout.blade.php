{{--
    Shared shell for the branded error pages (404, 500, 503).
    Self-contained on purpose: inline CSS, no Vite, no database, no auth,
    so it still renders when the thing that broke is the build or the DB.
    public/503.html is a static copy of this look for when PHP itself is down.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>@yield('title') · GadgetPlug</title>
    <link rel="icon" href="/favicon.ico">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        :root { --brand: #068B03; --brand-dark: #057002; --ink: #111827; --muted: #6b7280; --card: #fff; --bg: #F4F8F3; --soft: #e8f5e9; }
        @media (prefers-color-scheme: dark) {
            :root { --ink: #f3f4f6; --muted: #9ca3af; --card: #161b17; --bg: #0c100d; --soft: #13301a; }
        }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: var(--bg); color: var(--ink);
               min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px; }
        .card { background: var(--card); border-radius: 24px; padding: 40px 32px 32px; max-width: 440px; width: 100%; text-align: center;
                box-shadow: 0 10px 40px rgba(6,139,3,.08), 0 2px 8px rgba(0,0,0,.04); }
        .logo { height: 40px; margin: 0 auto 28px; display: block; }
        .icon { width: 84px; height: 84px; margin: 0 auto 22px; border-radius: 50%; background: var(--soft); color: var(--brand);
                display: flex; align-items: center; justify-content: center; position: relative; }
        .icon::after { content: ''; position: absolute; inset: 0; border-radius: 50%; border: 2px solid var(--brand); opacity: 0; animation: pulse 2.4s ease-out infinite; }
        @keyframes pulse { 0% { transform: scale(1); opacity: .45; } 100% { transform: scale(1.45); opacity: 0; } }
        h1 { font-size: 24px; font-weight: 800; letter-spacing: -.01em; margin-bottom: 10px; }
        p.lead { font-size: 15px; color: var(--muted); line-height: 1.6; margin-bottom: 24px; }
        .retry { font-size: 13px; color: var(--muted); margin-bottom: 18px; }
        .bar { height: 6px; background: var(--soft); border-radius: 99px; overflow: hidden; margin-top: 8px; }
        .bar span { display: block; height: 100%; width: 0; background: var(--brand); border-radius: 99px; transition: width 1s linear; }
        .btn { display: block; width: 100%; padding: 14px 20px; border-radius: 14px; font-size: 15px; font-weight: 700; text-decoration: none;
               border: 0; cursor: pointer; background: var(--brand); color: #fff; transition: background .15s, transform .1s; }
        .btn:hover { background: var(--brand-dark); }
        .btn:active { transform: scale(.98); }
        .btn.ghost { background: transparent; color: var(--brand); margin-top: 10px; box-shadow: inset 0 0 0 1.5px var(--brand); }
        .btn.ghost:hover { background: var(--soft); }
        .help { display: inline-block; margin-top: 18px; font-size: 14px; color: var(--brand); font-weight: 600; text-decoration: none; }
        .help:hover { text-decoration: underline; }
        .code { margin-top: 22px; font-size: 12px; color: var(--muted); opacity: .8; }
        @media (prefers-reduced-motion: reduce) { .icon::after { animation: none; } .bar span { transition: none; } }
    </style>
</head>
<body>
    <main class="card">
        <a href="/" aria-label="GadgetPlug home"><img class="logo" src="/images/logo.svg" alt="GadgetPlug"></a>
        <div class="icon" aria-hidden="true">@yield('icon')</div>
        <h1>@yield('heading')</h1>
        <p class="lead">@yield('message')</p>
        @yield('body')
        <p class="code">Error @yield('code')</p>
    </main>
    @stack('scripts')
</body>
</html>
