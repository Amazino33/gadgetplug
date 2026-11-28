<!DOCTYPE html>
<html lang="en" class="">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
    <meta name="csrf-token" content="{{ csrf_token() }}" />
    <title>{{ $config['stockTake']['reference'] }} · {{ $config['stockTake']['name'] }} — {{ $config['vendorName'] }}</title>
    <meta name="theme-color" content="#0F766E">
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Montserrat:wght@700;800&display=swap" rel="stylesheet" media="print" onload="this.media='all'" />
    <script>
        window.STOCK_TAKE_MANAGER = @json($config);
    </script>
    <script>if (localStorage.getItem('darkMode') === 'true') document.documentElement.classList.add('dark');</script>
    @viteReactRefresh
    @vite(['resources/js/stock-take-manager/main.jsx'])
</head>
<body>
    {{-- The Stock Take app for managers: results and approval on one screen. --}}
    <div id="stock-take-manager-root"></div>
</body>
</html>
