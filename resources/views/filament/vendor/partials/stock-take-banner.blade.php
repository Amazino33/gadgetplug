{{--
    A stock count waiting for this person (Phase 5): their own open count, or
    a branch task nobody has picked up where they count. Across the top of
    every panel page. "Start" shows the branch's sign-in QR to scan with the
    phone; "Count on this device" opens the Stock Take app here.
--}}
@php
    $vendor = filament()->getTenant();
    $user = auth()->user();
    $pending = $vendor instanceof \App\Models\Vendor && $user
        ? \App\Services\StockTake\StockTakePending::for($user, $vendor)
        : null;
@endphp

@if ($pending)
    @php
        $target = $pending['target'];
        $store = $pending['stock_take']->store;
        $overdue = $target['status'] === 'overdue';
        $behind = $target['status'] === 'behind';
    @endphp
    <div @class([
        'mb-6 w-full rounded-xl border p-4 sm:p-5',
        'border-red-300 bg-red-50 text-red-900 dark:border-red-700 dark:bg-red-950/40 dark:text-red-100' => $overdue,
        'border-teal-300 bg-teal-50 text-teal-900 dark:border-teal-700 dark:bg-teal-950/40 dark:text-teal-100' => ! $overdue,
    ])>
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="text-sm font-bold">
                    You have a pending stock count{{ $store ? ' at '.$store->name : '' }}:
                    {{ $target['done_today'] }} of {{ $target['target_today'] }} done today
                </p>
                <p class="mt-1 text-xs">
                    @if ($overdue)
                        Overdue: it was due by {{ \Carbon\CarbonImmutable::parse($target['ends_on'])->format('D j M') }}. {{ $target['remaining'] }} product(s) still to count.
                    @else
                        {{ $target['remaining'] }} product(s) left · {{ $target['days_left'] }} day(s) to go{{ $behind ? ' · behind today\'s target' : '' }}
                    @endif
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                @if ($store)
                    <a href="{{ route('stock-take.store-qr', ['vendor' => $vendor->slug, 'store' => $store->id]) }}" target="_blank"
                       class="inline-flex min-h-[44px] items-center justify-center rounded-lg bg-teal-700 px-4 text-sm font-bold text-white hover:bg-teal-800">
                        {{ $pending['started'] ? 'Resume' : 'Start' }} — scan the branch QR
                    </a>
                @endif
                <a href="{{ route('stock-take.index', ['vendor' => $vendor->slug]) }}"
                   class="inline-flex min-h-[44px] items-center justify-center rounded-lg border border-teal-700 px-4 text-sm font-bold text-teal-800 dark:text-teal-200">
                    Count on this device
                </a>
            </div>
        </div>
    </div>
@endif
