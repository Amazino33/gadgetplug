<div class="space-y-4">
    <p class="text-sm text-gray-600 dark:text-gray-300">
        Each branch has its own QR. Print it and stick it up at that branch. Counters and staff with a counting code scan it, pick their name and type their 6-digit code; the page lists only that branch's people.
    </p>

    <ul class="divide-y divide-gray-950/5 rounded-lg ring-1 ring-gray-950/5 dark:divide-white/10 dark:ring-white/10">
        @forelse ($branches as $branch)
            <li class="flex items-center justify-between gap-3 p-3 text-sm">
                <span class="font-semibold">{{ $branch['name'] }}</span>
                <a href="{{ $branch['print'] }}" target="_blank" class="font-semibold text-primary-600">Open and print</a>
            </li>
        @empty
            <li class="p-3 text-sm text-gray-500">You do not manage counters at any branch.</li>
        @endforelse
    </ul>

    @if ($shopUrl)
        <p class="text-xs text-gray-500 dark:text-gray-400">
            The old shop-wide QR still works until you retire it ("Retire the shop-wide QR").
        </p>
    @endif
</div>
