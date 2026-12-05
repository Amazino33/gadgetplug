<div class="space-y-4">
    <div class="flex flex-wrap gap-2">
        @foreach ($filters as $key => $label)
            @php $active = $this->filter === $key; @endphp
            <button type="button" wire:click="setFilter('{{ $key }}')"
                @class([
                    'rounded-full px-3 py-1 text-xs font-medium ring-1',
                    'bg-primary-600 text-white ring-primary-600' => $active,
                    'bg-white text-gray-700 ring-gray-950/10 hover:bg-gray-50 dark:bg-gray-900 dark:text-gray-300 dark:ring-white/10' => ! $active,
                ])>{{ $label }}</button>
        @endforeach
        <span wire:loading class="self-center text-xs text-gray-400">Loading…</span>
    </div>

    @if ($days->isEmpty())
        <p class="rounded-xl border border-dashed border-gray-200 px-4 py-8 text-center text-sm text-gray-500 dark:border-white/10 dark:text-gray-400">
            Nothing recorded here yet.
        </p>
    @endif

    @foreach ($days as $day => $entries)
        <section wire:key="day-{{ $day }}">
            <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $this->dayLabel($day) }}</h3>

            <ol class="divide-y divide-gray-100 overflow-hidden rounded-xl border border-gray-200 bg-white dark:divide-white/5 dark:border-white/10 dark:bg-gray-900">
                @foreach ($entries as $e)
                    <li wire:key="{{ $e['key'] }}" class="flex gap-3 px-4 py-3">
                        <span @class([
                            'mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full',
                            'bg-green-500' => $e['kind'] === 'in',
                            'bg-red-500' => $e['kind'] === 'out',
                            'bg-amber-500' => $e['kind'] === 'correction',
                            'bg-sky-500' => $e['kind'] === 'edit',
                            'bg-violet-500' => $e['kind'] === 'barcode',
                            'bg-gray-400' => $e['kind'] === 'hold',
                        ])></span>

                        <div class="min-w-0 flex-1">
                            <div class="flex items-start justify-between gap-3">
                                <p class="text-sm font-semibold text-gray-950 dark:text-white">{{ $e['title'] }}</p>

                                @if ($e['qty'] !== null)
                                    <span @class([
                                        'shrink-0 text-sm font-bold tabular-nums',
                                        'text-green-600 dark:text-green-400' => $e['kind'] === 'in',
                                        'text-red-600 dark:text-red-400' => $e['kind'] === 'out',
                                        'text-amber-600 dark:text-amber-400' => $e['kind'] === 'correction',
                                        'text-gray-500 dark:text-gray-400' => $e['kind'] === 'hold',
                                    ])>{{ $e['qty'] }}</span>
                                @endif
                            </div>

                            @foreach ($e['changes'] as [$label, $from, $to])
                                <p class="mt-0.5 text-sm text-gray-700 dark:text-gray-300">
                                    <span class="text-gray-500 dark:text-gray-400">{{ $label }}:</span>
                                    <span class="line-through decoration-gray-400/70">{{ $from }}</span>
                                    <span class="text-gray-400">→</span>
                                    <span class="font-medium">{{ $to }}</span>
                                </p>
                            @endforeach

                            @foreach ($e['details'] as $detail)
                                <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-400">{{ $detail }}</p>
                            @endforeach

                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                {{ $e['time'] }}
                                @if ($e['who']) · {{ $e['who'] }} @endif
                                @if ($e['reference']) · <span class="font-medium text-gray-700 dark:text-gray-300">{{ $e['reference'] }}</span> @endif
                                @if ($e['store']) · {{ $e['store'] }} @endif
                            </p>
                        </div>
                    </li>
                @endforeach
            </ol>
        </section>
    @endforeach

    @if ($next)
        <div class="text-center">
            <x-filament::button color="gray" size="sm" wire:click="loadMore" wire:loading.attr="disabled">Load more</x-filament::button>
        </div>
    @endif
</div>
