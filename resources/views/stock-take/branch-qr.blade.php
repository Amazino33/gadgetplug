<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $store->name }} — Stock Take sign-in QR</title>
    <style>
        body { margin:0; font-family: system-ui,-apple-system,'Segoe UI',sans-serif; color:#111827; background:#fff; }
        main { max-width: 640px; margin: 0 auto; padding: 32px 16px; text-align: center; }
        .brand { font-size: 14px; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; color: #0f766e; }
        h1 { font-size: 56px; line-height: 1.05; margin: 12px 0 4px; }
        .shop { font-size: 20px; color: #4b5563; margin: 0 0 24px; }
        .qr svg { width: 360px; height: 360px; max-width: 100%; }
        .how { font-size: 20px; margin: 20px 0 4px; font-weight: 700; }
        .small { font-size: 14px; color: #6b7280; word-break: break-all; }
        .print { margin-top: 24px; font-size: 18px; padding: 12px 20px; border-radius: 12px; border: 2px solid #0f766e; background: #0f766e; color: #fff; font-weight: 700; }
        @media print { .print, .small { display: none; } main { padding-top: 0; } }
    </style>
</head>
<body>
<main>
    <div class="brand">Stock Take</div>
    <h1>{{ $store->name }}</h1>
    <p class="shop">{{ $vendor->name }}</p>
    <div class="qr">{{ $svg }}</div>
    <p class="how">Scan with your phone, pick your name, type your code.</p>
    <p class="small">{{ $url }}</p>
    <button class="print" type="button" onclick="window.print()">Print</button>
</main>
</body>
</html>
