<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Link closed — GadgetPlug</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-gray-50 text-gray-900">
<main class="mx-auto max-w-md p-4">
    <h1 class="text-lg font-bold">Monthly statement</h1>
    <div class="mt-4 rounded-lg bg-amber-50 p-4 text-sm text-amber-800">
        @if ($link?->isRevoked())
            This link was withdrawn by the sender. Ask them for a new one.
        @else
            This link has expired or is no longer valid. Ask the sender for a new one.
        @endif
    </div>
</main>
</body>
</html>
