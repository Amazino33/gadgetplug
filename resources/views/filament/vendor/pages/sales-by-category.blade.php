@php
    $money = fn ($v) => $v === null ? '—' : ($v < 0 ? '−' : '').'₦'.number_format(abs((float) $v), 2);
    // "193,758": whole numbers with thousands separators, halves as ½.
    $qty = fn ($v) => \App\Support\Quantity::display($v);
    $pct = fn ($v) => $v === null ? '—' : number_format((float) $v, 1).'%';
    $th = 'px-3 py-2 text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap';
    $td = 'px-3 py-2 whitespace-nowrap';
    $loss = fn ($row) => $sees['profit'] && $row['costed_sales'] > 0 && $row['profit'] < 0;
    // A row with no cost on any line shows "No cost" rather than a 0 profit.
    $profitText = fn ($row) => $row['costed_sales'] > 0 ? $money($row['profit']) : ($row['sales'] > 0 ? 'No cost' : '—');
    $nameOf = fn ($c, $parent) => ($c['direct'] ?? false) ? $parent['name'].' (not in a sub-category)' : $c['name'];
@endphp

<x-filament-panels::page>
    {{ $this->form }}

    <p class="text-sm text-gray-500 dark:text-gray-400">
        {{ $period }} · quantities in single units (a crate of 12 counts as 12) · stock is what is on the shelf now.
        Refunds are not taken off here.
    </p>

    {{-- ── Totals ─────────────────────────────────────────────────── --}}
    <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
        @php
            $tiles = array_values(array_filter([
                ['Categories', number_format(count($rows)), number_format($totals['products']).' products'],
                $sees['sales'] ? ['Sales', $money($totals['sales']), $qty($totals['qty']).' units sold'] : ['Units sold', $qty($totals['qty']), 'in this period'],
                $sees['profit'] ? ['Gross profit', $money($totals['profit']), 'Margin '.$pct($totals['margin']).' on items with a cost'] : null,
                $sees['value'] ? ['Stock value', $money($totals['stock_value']), $qty($totals['on_hand']).' units on hand, at cost'] : ['Units on hand', $qty($totals['on_hand']), 'on the shelf now'],
            ]));
        @endphp
        @foreach ($tiles as [$label, $value, $note])
            <div class="fi-section rounded-xl bg-white p-3 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</p>
                <p class="mt-1 text-lg font-bold tracking-tight text-gray-950 dark:text-white sm:text-xl">{{ $value }}</p>
                <p class="mt-0.5 truncate text-xs text-gray-500 dark:text-gray-400">{{ $note }}</p>
            </div>
        @endforeach
    </div>

    {{-- Fades under the loading dots while it reloads (resources/js/panel-loading.js). --}}
    <div data-loading-area class="space-y-4">

    {{-- ── One category's products ────────────────────────────────── --}}
    @if ($drill !== null)
        <div wire:key="drill-{{ $this->drillCategory }}-{{ $this->drillOnly ? 1 : 0 }}"
            x-data x-init="$nextTick(() => setTimeout(() => $el.scrollIntoView({ behavior: 'smooth', block: 'start' }), 50))"
            class="scroll-mt-20 rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="flex items-center justify-between gap-3 p-4">
                <div>
                    <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ $drillName }}</h3>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ number_format(count($drill)) }} products, biggest sellers first.</p>
                </div>
                <x-filament::button size="sm" color="gray" wire:click="closeDrill">Close</x-filament::button>
            </div>

            <div class="divide-y divide-gray-100 border-t border-gray-100 dark:divide-white/10 dark:border-white/10 sm:hidden">
                @forelse ($drill as $p)
                    <div class="px-4 py-3 text-sm">
                        <div class="flex items-start justify-between gap-3">
                            <p class="min-w-0 font-medium text-gray-950 dark:text-white">{{ $p['name'] }}</p>
                            <p @class(['shrink-0 font-semibold', 'text-danger-600 dark:text-danger-400' => $loss($p), 'text-gray-950 dark:text-white' => ! $loss($p)])>
                                {{ $sees['profit'] ? $profitText($p) : ($sees['sales'] ? $money($p['sales']) : $qty($p['qty']).' sold') }}
                            </p>
                        </div>
                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">
                            {{ $qty($p['qty']) }} sold
                            @if ($sees['sales']) · {{ $money($p['sales']) }} @endif
                            @if ($sees['profit'] && $p['margin'] !== null) · {{ $pct($p['margin']) }} margin @endif
                            · {{ $qty($p['on_hand']) }} on hand
                        </p>
                    </div>
                @empty
                    <p class="px-4 py-6 text-center text-sm text-gray-500">Nothing sold or in stock here.</p>
                @endforelse
            </div>

            <div class="hidden overflow-x-auto sm:block">
                <table class="w-full text-left text-sm">
                    <thead class="border-y border-gray-100 dark:border-white/10"><tr>
                        <th class="{{ $th }}">Product</th>
                        <th class="{{ $th }} text-right">Qty sold</th>
                        @if ($sees['sales'])<th class="{{ $th }} text-right">Sales</th>@endif
                        @if ($sees['cost'])<th class="{{ $th }} text-right">Cost</th>@endif
                        @if ($sees['profit'])<th class="{{ $th }} text-right">Profit</th><th class="{{ $th }} text-right">Margin</th>@endif
                        <th class="{{ $th }} text-right">On hand</th>
                        @if ($sees['value'])<th class="{{ $th }} text-right">Stock value</th>@endif
                    </tr></thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                        @forelse ($drill as $p)
                            <tr>
                                <td class="{{ $td }} font-medium text-gray-950 dark:text-white">{{ $p['name'] }}</td>
                                <td class="{{ $td }} text-right">{{ $qty($p['qty']) }}</td>
                                @if ($sees['sales'])<td class="{{ $td }} text-right">{{ $money($p['sales']) }}</td>@endif
                                @if ($sees['cost'])<td class="{{ $td }} text-right">{{ $p['costed_sales'] > 0 ? $money($p['cost']) : '—' }}</td>@endif
                                @if ($sees['profit'])
                                    <td @class([$td, 'text-right font-medium', 'text-danger-600 dark:text-danger-400' => $loss($p)])>{{ $profitText($p) }}</td>
                                    <td class="{{ $td }} text-right">{{ $pct($p['margin']) }}</td>
                                @endif
                                <td class="{{ $td }} text-right">{{ $qty($p['on_hand']) }}</td>
                                @if ($sees['value'])<td class="{{ $td }} text-right">{{ $money($p['stock_value']) }}</td>@endif
                            </tr>
                        @empty
                            <tr><td colspan="9" class="px-3 py-6 text-center text-gray-500">Nothing sold or in stock here.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- ── Categories ─────────────────────────────────────────────── --}}
    <div class="rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
        {{-- Phones: one card per category; sub-categories fold out beneath. --}}
        <div class="divide-y divide-gray-100 dark:divide-white/10 sm:hidden">
            @forelse ($rows as $row)
                <div wire:key="cm-{{ $row['id'] }}" x-data="{ open: false }">
                    <div class="flex items-start gap-2 px-4 py-3">
                        @if ($row['children'])
                            <button type="button" x-on:click="open = ! open" class="mt-0.5 text-gray-400" :aria-expanded="open" aria-label="Show sub-categories">
                                <x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4 transition" x-bind:class="open && 'rotate-90'" />
                            </button>
                        @endif
                        <button type="button" wire:click="drill({{ $row['id'] }})" class="min-w-0 flex-1 text-left">
                            <div class="flex items-start justify-between gap-3">
                                <p class="font-medium text-gray-950 dark:text-white">{{ $row['name'] }}</p>
                                <p @class(['shrink-0 font-semibold', 'text-danger-600 dark:text-danger-400' => $loss($row), 'text-gray-950 dark:text-white' => ! $loss($row)])>
                                    {{ $sees['sales'] ? $money($row['sales']) : $qty($row['qty']).' sold' }}
                                </p>
                            </div>
                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                @if ($sees['sales']) {{ $pct($row['share']) }} of sales · @endif
                                @if ($sees['profit']) {{ $profitText($row) }} profit @if ($row['margin'] !== null) ({{ $pct($row['margin']) }}) @endif · @endif
                                {{ $qty($row['on_hand']) }} on hand
                            </p>
                            @if ($sees['sales'] && $row['share'])
                                <div class="mt-1.5 h-1 rounded-full bg-gray-100 dark:bg-white/10"><div class="h-1 rounded-full bg-primary-500" style="width: {{ min(100, $row['share']) }}%"></div></div>
                            @endif
                        </button>
                    </div>
                    @if ($row['children'])
                        <div x-show="open" x-cloak class="divide-y divide-gray-100 bg-gray-50 dark:divide-white/10 dark:bg-white/5">
                            @foreach ($row['children'] as $c)
                                <button type="button" wire:click="drill({{ $c['id'] }}, {{ ($c['direct'] ?? false) ? 'true' : 'false' }})" class="block w-full py-2.5 pl-10 pr-4 text-left text-sm">
                                    <div class="flex justify-between gap-3">
                                        <span class="text-gray-800 dark:text-gray-200">{{ $nameOf($c, $row) }}</span>
                                        <span class="shrink-0 text-gray-700 dark:text-gray-300">{{ $sees['sales'] ? $money($c['sales']) : $qty($c['qty']) }}</span>
                                    </div>
                                    <p class="text-xs text-gray-500 dark:text-gray-400">
                                        @if ($sees['sales']) {{ $pct($c['share']) }} of sales · @endif
                                        @if ($sees['profit']) {{ $profitText($c) }} profit · @endif
                                        {{ $qty($c['on_hand']) }} on hand
                                    </p>
                                </button>
                            @endforeach
                        </div>
                    @endif
                </div>
            @empty
                <p class="px-4 py-8 text-center text-sm text-gray-500">Nothing sold and no stock in this period.</p>
            @endforelse
        </div>

        {{-- Wider screens: the full table. --}}
        <div class="hidden overflow-x-auto sm:block">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-gray-100 dark:border-white/10"><tr>
                    <th class="{{ $th }}">Category</th>
                    <th class="{{ $th }} text-right">Qty sold</th>
                    @if ($sees['sales'])<th class="{{ $th }} text-right">Sales</th><th class="{{ $th }} text-right">Share</th>@endif
                    @if ($sees['cost'])<th class="{{ $th }} text-right">Cost</th>@endif
                    @if ($sees['profit'])<th class="{{ $th }} text-right">Profit</th><th class="{{ $th }} text-right">Margin</th>@endif
                    <th class="{{ $th }} text-right">On hand</th>
                    @if ($sees['value'])<th class="{{ $th }} text-right">Stock value</th>@endif
                    <th class="{{ $th }} text-right">Products</th>
                </tr></thead>
                @forelse ($rows as $row)
                    <tbody wire:key="ct-{{ $row['id'] }}" x-data="{ open: false }" class="border-b border-gray-100 last:border-0 dark:border-white/10">
                        <tr class="cursor-pointer hover:bg-gray-50 dark:hover:bg-white/5" wire:click="drill({{ $row['id'] }})">
                            <td class="{{ $td }} font-medium text-gray-950 dark:text-white">
                                @if ($row['children'])
                                    <button type="button" x-on:click.stop="open = ! open" class="-ml-1 mr-1 align-middle text-gray-400 hover:text-gray-700" :aria-expanded="open" aria-label="Show sub-categories">
                                        <x-filament::icon icon="heroicon-m-chevron-right" class="inline h-4 w-4 transition" x-bind:class="open && 'rotate-90'" />
                                    </button>
                                @endif
                                {{ $row['name'] }}
                                @if ($row['children'])<span class="ml-1 text-xs font-normal text-gray-400">{{ count($row['children']) }}</span>@endif
                            </td>
                            <td class="{{ $td }} text-right">{{ $qty($row['qty']) }}</td>
                            @if ($sees['sales'])
                                <td class="{{ $td }} text-right font-medium">{{ $money($row['sales']) }}</td>
                                <td class="{{ $td }} text-right">
                                    <div class="flex items-center justify-end gap-2">
                                        <div class="hidden h-1.5 w-16 rounded-full bg-gray-100 dark:bg-white/10 md:block"><div class="h-1.5 rounded-full bg-primary-500" style="width: {{ min(100, (float) $row['share']) }}%"></div></div>
                                        {{ $pct($row['share']) }}
                                    </div>
                                </td>
                            @endif
                            @if ($sees['cost'])<td class="{{ $td }} text-right">{{ $row['costed_sales'] > 0 ? $money($row['cost']) : '—' }}</td>@endif
                            @if ($sees['profit'])
                                <td @class([$td, 'text-right font-medium', 'text-danger-600 dark:text-danger-400' => $loss($row)])>{{ $profitText($row) }}</td>
                                <td class="{{ $td }} text-right">{{ $pct($row['margin']) }}</td>
                            @endif
                            <td class="{{ $td }} text-right">{{ $qty($row['on_hand']) }}</td>
                            @if ($sees['value'])<td class="{{ $td }} text-right">{{ $money($row['stock_value']) }}</td>@endif
                            <td class="{{ $td }} text-right">{{ number_format($row['products']) }}</td>
                        </tr>
                        @foreach ($row['children'] as $c)
                            <tr x-show="open" x-cloak class="cursor-pointer bg-gray-50/60 text-gray-700 hover:bg-gray-100 dark:bg-white/5 dark:text-gray-300" wire:click="drill({{ $c['id'] }}, {{ ($c['direct'] ?? false) ? 'true' : 'false' }})">
                                <td class="{{ $td }} pl-10">{{ $nameOf($c, $row) }}</td>
                                <td class="{{ $td }} text-right">{{ $qty($c['qty']) }}</td>
                                @if ($sees['sales'])
                                    <td class="{{ $td }} text-right">{{ $money($c['sales']) }}</td>
                                    <td class="{{ $td }} text-right">{{ $pct($c['share']) }}</td>
                                @endif
                                @if ($sees['cost'])<td class="{{ $td }} text-right">{{ $c['costed_sales'] > 0 ? $money($c['cost']) : '—' }}</td>@endif
                                @if ($sees['profit'])
                                    <td @class([$td, 'text-right', 'text-danger-600 dark:text-danger-400' => $loss($c)])>{{ $profitText($c) }}</td>
                                    <td class="{{ $td }} text-right">{{ $pct($c['margin']) }}</td>
                                @endif
                                <td class="{{ $td }} text-right">{{ $qty($c['on_hand']) }}</td>
                                @if ($sees['value'])<td class="{{ $td }} text-right">{{ $money($c['stock_value']) }}</td>@endif
                                <td class="{{ $td }} text-right">{{ number_format($c['products']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                @empty
                    <tbody><tr><td colspan="10" class="px-3 py-8 text-center text-gray-500">Nothing sold and no stock in this period.</td></tr></tbody>
                @endforelse
                @if ($rows)
                    <tfoot class="border-t-2 border-gray-200 font-semibold text-gray-950 dark:border-white/20 dark:text-white"><tr>
                        <td class="{{ $td }}">Total</td>
                        <td class="{{ $td }} text-right">{{ $qty($totals['qty']) }}</td>
                        @if ($sees['sales'])<td class="{{ $td }} text-right">{{ $money($totals['sales']) }}</td><td class="{{ $td }} text-right">100%</td>@endif
                        @if ($sees['cost'])<td class="{{ $td }} text-right">{{ $money($totals['cost']) }}</td>@endif
                        @if ($sees['profit'])<td class="{{ $td }} text-right">{{ $money($totals['profit']) }}</td><td class="{{ $td }} text-right">{{ $pct($totals['margin']) }}</td>@endif
                        <td class="{{ $td }} text-right">{{ $qty($totals['on_hand']) }}</td>
                        @if ($sees['value'])<td class="{{ $td }} text-right">{{ $money($totals['stock_value']) }}</td>@endif
                        <td class="{{ $td }} text-right">{{ number_format($totals['products']) }}</td>
                    </tr></tfoot>
                @endif
            </table>
        </div>
    </div>

    </div>
</x-filament-panels::page>
