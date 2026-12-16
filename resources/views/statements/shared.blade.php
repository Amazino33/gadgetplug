<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>Monthly statement — {{ $statement->store?->name }} — GadgetPlug</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-gray-50 text-gray-900">
<main class="mx-auto max-w-md p-4">
    <h1 class="text-lg font-bold">Monthly statement</h1>
    <p class="mt-1 text-sm text-gray-600">{{ $statement->store?->name }} · {{ $statement->period_label }}</p>

    @if ($statement->isReplaced())
        <div class="mt-4 rounded-lg bg-amber-50 p-4 text-sm font-semibold text-amber-900 ring-1 ring-amber-600/20">
            A newer version of this statement exists. Ask for the latest one.
        </div>
    @endif

    <div class="mt-4 rounded-lg bg-white p-4 text-sm ring-1 ring-gray-200">
        <dl class="grid grid-cols-3 gap-y-2">
            <dt class="text-gray-500">Reference</dt><dd class="col-span-2 font-mono">{{ $statement->reference }}</dd>
            <dt class="text-gray-500">Version</dt><dd class="col-span-2">{{ $statement->version }}</dd>
            <dt class="text-gray-500">Finalised</dt>
            <dd class="col-span-2">{{ $statement->finalised_at->copy()->setTimezone(\App\Support\Pos\BusinessDate::timezone())->format('j M Y, g:ia') }}, by {{ $statement->roleLabel() }}</dd>
            @if ($statement->is_provisional)
                <dt class="text-gray-500">Status</dt><dd class="col-span-2 font-semibold text-red-700">Provisional — some items were still open</dd>
            @endif
        </dl>

        <a href="{{ $pdfUrl }}" class="mt-4 block rounded-lg bg-gray-900 px-4 py-3 text-center font-semibold text-white">Open the statement (PDF)</a>
    </div>

    <p class="mt-4 text-xs text-gray-500">
        This link works until {{ $link->expires_at->copy()->setTimezone(\App\Support\Pos\BusinessDate::timezone())->format('j M Y') }}.
        Please do not forward it.
    </p>
</main>
</body>
</html>
