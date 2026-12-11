@php
    $money = fn ($v) => $v === null ? '—' : ($v < 0 ? '−' : '').'₦'.number_format(abs((float) $v), 2);
    $qty = fn ($v) => \App\Support\Quantity::format(\App\Support\Quantity::of($v));
    $tz = config('reporting.timezone', 'Africa/Lagos');
    $time = fn ($v, $f = 'd M, H:i') => $v ? \Illuminate\Support\Carbon::parse($v, 'UTC')->setTimezone($tz)->format($f) : '';
    $badge = [
        'loss'    => ['Loss', 'bg-danger-50 text-danger-700 ring-danger-600/20 dark:bg-danger-400/10 dark:text-danger-400'],
        'low'     => ['Low margin', 'bg-warning-50 text-warning-700 ring-warning-600/20 dark:bg-warning-400/10 dark:text-warning-400'],
        'no_cost' => ['No cost', 'bg-gray-50 text-gray-600 ring-gray-500/20 dark:bg-white/5 dark:text-gray-400'],
        'ok'      => ['OK', 'bg-success-50 text-success-700 ring-success-600/20 dark:bg-success-400/10 dark:text-success-400'],
    ];
    $sortIcon = fn ($col) => $this->sort === $col ? ($this->dir === 'asc' ? ' ↑' : ' ↓') : '';
    $th = 'px-3 py-2 text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap';
    $td = 'px-3 py-2 whitespace-nowrap';
@endphp

<x-filament-panels::page>
    {{ $this->form }}

    <p class="text-sm text-gray-500 dark:text-gray-400">{{ $period }}</p>

    @if ($seesProfit && ($correction = \App\Services\Reporting\ProfitNotes::correction()))
        <div class="rounded-xl bg-gray-50 p-3 text-sm text-gray-700 ring-1 ring-gray-950/5 dark:bg-white/5 dark:text-gray-300">
            {{ $correction }} Returned goods go back into stock at what they cost, so a refund only takes off the profit those goods made.
        </div>
    @endif

    {{-- ── Summary tiles ─────────────────────────────────────────── --}}
    <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
        @php
            $tiles = array_values(array_filter([
                ['Total sales', $money($summary['sales']), number_format($summary['products']).' products', null, true],
                $seesCost ? ['Total cost', $money($summary['cost']), 'of goods sold', null, true] : null,
                $seesProfit ? ['Gross profit', $money($summary['profit']),
                    $summary['profit_after_refunds'] !== null && $summary['refunds'] > 0
                        ? 'After refunds: '.$money($summary['profit_after_refunds'])
                        : 'on items with a cost', null, $summary['profit'] >= 0] : null,
                $seesProfit ? ['Margin', $summary['margin'] === null ? '—' : number_format($summary['margin'], 1).'%', 'on items with a cost', null, true] : null,
                $seesProfit ? ['Loss lines', number_format($summary['loss_lines']), $money(-$summary['loss_naira']).' lost', 'loss', $summary['loss_lines'] === 0] : null,
                $seesProfit ? ['Low-margin lines', number_format($summary['low_lines']), 'under '.rtrim(rtrim(number_format($lowMargin, 1), '0'), '.').'% margin', 'low', true] : null,
                $seesProfit ? ['No-cost lines', number_format($summary['no_cost_lines']), $money($summary['no_cost_sales']).' of sales', 'no_cost', true] : null,
                ['Receipts', number_format($summary['receipts']), $summary['refunds'] ? $money($summary['refunds']).' refunded' : number_format($summary['lines']).' lines', 'receipts', true],
            ]));
        @endphp

        @foreach ($tiles as [$label, $value, $note, $target, $good])
            <button type="button"
                @if ($target === 'receipts') wire:click="setTab('sales')" @elseif ($target) wire:click="setStatus('{{ $target }}')" @endif
                @class([
                    'fi-section rounded-xl bg-white p-3 text-left shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10',
                    'cursor-default' => $target === null,
                    'hover:ring-primary-500' => $target !== null,
                    'ring-2 ring-primary-500' => $target !== null && $target === $this->status && $this->tab === 'products',
                ])>
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</p>
                <p @class([
                    'mt-1 text-lg font-bold tracking-tight sm:text-xl',
                    'text-gray-950 dark:text-white' => $good,
                    'text-danger-600 dark:text-danger-400' => ! $good,
                ])>{{ $value }}</p>
                <p class="mt-0.5 truncate text-xs text-gray-500 dark:text-gray-400">{{ $note }}</p>
            </button>
        @endforeach
    </div>

    {{-- ── Tabs, search, export ──────────────────────────────────── --}}
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="grid grid-cols-2 gap-1 rounded-xl bg-gray-100 p-1 dark:bg-white/5 sm:flex" role="tablist">
            @foreach ($tabs as $key => $label)
                <button type="button" role="tab" wire:click="setTab('{{ $key }}')" aria-selected="{{ $this->tab === $key ? 'true' : 'false' }}"
                    @class([
                        'whitespace-nowrap rounded-lg px-3 py-1.5 text-center text-sm font-medium',
                        'bg-white text-gray-950 shadow-sm dark:bg-gray-800 dark:text-white' => $this->tab === $key,
                        'text-gray-600 hover:text-gray-950 dark:text-gray-400 dark:hover:text-white' => $this->tab !== $key,
                    ])>{{ $label }}</button>
            @endforeach
        </div>

        <div class="flex gap-2">
            <input type="search" wire:model.live.debounce.400ms="search"
                placeholder="{{ $this->tab === 'sales' ? 'Receipt or product' : 'Search product' }}"
                class="block w-full min-w-0 rounded-lg border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white sm:w-56">
            <x-filament::button size="sm" color="gray" wire:click="export('csv')" icon="heroicon-m-arrow-down-tray">CSV</x-filament::button>
            <x-filament::button size="sm" color="gray" wire:click="export('xlsx')" icon="heroicon-m-arrow-down-tray">Excel</x-filament::button>
        </div>
    </div>

    {{-- Fades under the loading dots while it reloads (resources/js/panel-loading.js). --}}
    <div data-loading-area>

    {{-- ══ Tab 1: by product ═══════════════════════════════════════ --}}
    @if ($this->tab === 'products')
        <div class="mb-3 sm:hidden">
            <label class="sr-only" for="sp-sort">Sort</label>
            <select id="sp-sort" wire:change="setSort($event.target.value)"
                class="block w-full rounded-lg border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white">
                @foreach (array_filter([
                    'profit:asc'  => $seesProfit ? 'Lowest profit first' : null,
                    'profit:desc' => $seesProfit ? 'Highest profit first' : null,
                    'margin:asc'  => $seesProfit ? 'Lowest margin first' : null,
                    'sales:desc'  => 'Most sales (₦) first',
                    'qty:desc'    => 'Most sold first',
                    'product:asc' => 'Name, A to Z',
                ]) as $value => $label)
                    <option value="{{ $value }}" @selected($value === $this->sort.':'.$this->dir)>{{ $label }}</option>
                @endforeach
            </select>
        </div>

        @if ($counts)
            <div class="mb-3 flex flex-wrap gap-2">
                @foreach (['all' => 'All', 'loss' => 'Loss', 'low' => 'Low margin', 'no_cost' => 'No cost', 'ok' => 'OK'] as $key => $label)
                    @php $active = ($key === 'all' && $this->status === null) || $key === $this->status; @endphp
                    <button type="button" wire:click="setStatus({{ $key === 'all' ? 'null' : "'{$key}'" }})"
                        @class([
                            'rounded-full px-3 py-1 text-xs font-medium ring-1',
                            'bg-primary-600 text-white ring-primary-600' => $active,
                            'bg-white text-gray-700 ring-gray-950/10 hover:bg-gray-50 dark:bg-gray-900 dark:text-gray-300 dark:ring-white/10' => ! $active,
                        ])>{{ $label }} <span class="opacity-75">{{ number_format($counts[$key]) }}</span></button>
                @endforeach
            </div>
        @endif

        @if ($drill)
            <div wire:key="drill-{{ $this->drillProduct }}-{{ md5((string) $this->drillUnit) }}"
                x-data x-init="$nextTick(() => setTimeout(() => $el.scrollIntoView({ behavior: 'smooth', block: 'start' }), 50))"
                class="mb-4 scroll-mt-20 rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <div class="flex items-center justify-between gap-3 p-4">
                    <div>
                        <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ optional($drill->first())->product_name }} · {{ $this->drillUnit }}</h3>
                        <p class="text-sm text-gray-500 dark:text-gray-400">Every sale of it in this period ({{ number_format($drill->total()) }}).</p>
                    </div>
                    <x-filament::button size="sm" color="gray" wire:click="closeDrill">Close</x-filament::button>
                </div>
                <div class="divide-y divide-gray-100 border-t border-gray-100 dark:divide-white/10 dark:border-white/10 sm:hidden">
                    @foreach ($drill as $l)
                        <div class="px-4 py-3 text-sm">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    @if ($l->channel === 'pos')
                                        <a href="{{ route('pos.receipt', $l->sale_id) }}" target="_blank" class="font-medium text-primary-600 dark:text-primary-400">{{ $l->receipt }}</a>
                                    @else
                                        <span class="font-medium">{{ $l->receipt }}</span> <span class="text-xs text-gray-400">online</span>
                                    @endif
                                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $time($l->sold_at) }} · {{ $cashiers[$l->cashier_id] ?? ($l->channel === 'online' ? 'Online' : '—') }}</p>
                                </div>
                                @if ($seesProfit)
                                    <p @class(['shrink-0 font-semibold', 'text-danger-600 dark:text-danger-400' => $l->line_profit !== null && $l->line_profit < 0, 'text-gray-950 dark:text-white' => ! ($l->line_profit !== null && $l->line_profit < 0)])>{{ $l->line_profit === null ? 'No cost' : $money($l->line_profit) }}</p>
                                @endif
                            </div>
                            <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">
                                {{ $qty($l->qty_sold) }} {{ $l->unit_name }} · {{ $money($l->net_total) }}
                                @if ((float) $l->discount > 0) · {{ $money($l->discount) }} off @endif
                                @if ($seesCost) · cost {{ $l->line_cost === null ? 'none' : $money($l->line_cost) }}@if ($l->cost_source && $l->cost_source !== 'batch') ({{ str_replace('_', ' ', $l->cost_source) }})@endif @endif
                            </p>
                        </div>
                    @endforeach
                </div>
                <div class="hidden overflow-x-auto sm:block">
                    <table class="w-full text-left text-sm">
                        <thead class="border-y border-gray-100 dark:border-white/10"><tr>
                            <th class="{{ $th }}">Receipt</th><th class="{{ $th }}">Time</th><th class="{{ $th }}">Cashier</th>
                            <th class="{{ $th }} text-right">Qty</th><th class="{{ $th }}">Unit</th>
                            <th class="{{ $th }} text-right">Price</th><th class="{{ $th }} text-right">Discount</th><th class="{{ $th }} text-right">Line total</th>
                            @if ($seesCost)<th class="{{ $th }} text-right">Cost</th>@endif
                            @if ($seesProfit)<th class="{{ $th }} text-right">Profit</th>@endif
                        </tr></thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                            @foreach ($drill as $l)
                                <tr>
                                    <td class="{{ $td }}">
                                        @if ($l->channel === 'pos')
                                            <a href="{{ route('pos.receipt', $l->sale_id) }}" target="_blank" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $l->receipt }}</a>
                                        @else
                                            <span class="font-medium">{{ $l->receipt }}</span> <span class="text-xs text-gray-400">online</span>
                                        @endif
                                    </td>
                                    <td class="{{ $td }} text-gray-600 dark:text-gray-300">{{ $time($l->sold_at) }}</td>
                                    <td class="{{ $td }} text-gray-600 dark:text-gray-300">{{ $cashiers[$l->cashier_id] ?? ($l->channel === 'online' ? 'Online' : '—') }}</td>
                                    <td class="{{ $td }} text-right">{{ $qty($l->qty_sold) }}</td>
                                    <td class="{{ $td }}">{{ $l->unit_name }}</td>
                                    <td class="{{ $td }} text-right">{{ (float) $l->qty_sold > 0 ? $money(($l->net_total + $l->discount) / $l->qty_sold) : '—' }}</td>
                                    <td class="{{ $td }} text-right">{{ (float) $l->discount > 0 ? $money($l->discount) : '—' }}</td>
                                    <td class="{{ $td }} text-right">{{ $money($l->net_total) }}</td>
                                    @if ($seesCost)<td class="{{ $td }} text-right">{{ $l->line_cost === null ? 'No cost' : $money($l->line_cost) }}@if ($l->cost_source && $l->cost_source !== 'batch') <span class="text-xs text-gray-400" title="Cost source">({{ str_replace('_', ' ', $l->cost_source) }})</span>@endif</td>@endif
                                    @if ($seesProfit)<td @class([$td, 'text-right font-medium', 'text-danger-600 dark:text-danger-400' => $l->line_profit !== null && $l->line_profit < 0])>{{ $l->line_profit === null ? '—' : $money($l->line_profit) }}</td>@endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @include('filament.vendor.pages.partials.sales-profit-pager', ['paginator' => $drill, 'method' => 'goToDrillPage'])
            </div>
        @endif

        <div class="rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="divide-y divide-gray-100 dark:divide-white/10 sm:hidden">
                @forelse ($rows as $r)
                    @php $isLoss = $r->profit !== null && $r->profit < 0; @endphp
                    <button type="button" wire:key="pm-{{ $r->product_id }}-{{ md5($r->unit_name) }}"
                        wire:click="drill({{ $r->product_id }}, @js($r->unit_name))"
                        class="block w-full px-4 py-3 text-left active:bg-gray-50 dark:active:bg-white/5">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="font-medium text-gray-950 dark:text-white">{{ $r->product }}</p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $qty($r->qty) }} × {{ $r->unit_name }} · avg {{ $money($r->avg_price) }}</p>
                            </div>
                            <div class="shrink-0 text-right">
                                @if ($seesProfit)
                                    <p @class(['font-semibold', 'text-danger-600 dark:text-danger-400' => $isLoss, 'text-gray-950 dark:text-white' => ! $isLoss])>{{ $money($r->profit) }}</p>
                                    <span class="mt-0.5 inline-flex rounded-md px-1.5 py-0.5 text-xs font-medium ring-1 {{ $badge[$r->status][1] }}">{{ $badge[$r->status][0] }}</span>
                                @else
                                    <p class="font-semibold text-gray-950 dark:text-white">{{ $money($r->sales) }}</p>
                                @endif
                            </div>
                        </div>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            Sales {{ $money($r->sales) }}
                            @if ($seesCost) · cost {{ $money($r->cost) }} @endif
                            @if ($seesProfit && $r->margin !== null) · {{ number_format($r->margin, 1) }}% margin @endif
                            @if ($seesProfit && $r->status !== 'no_cost' && $r->no_cost_lines > 0) · +{{ $r->no_cost_lines }} no cost @endif
                        </p>
                    </button>
                @empty
                    <p class="px-4 py-8 text-center text-sm text-gray-500 dark:text-gray-400">Nothing sold matches these filters.</p>
                @endforelse
            </div>
            <div class="hidden overflow-x-auto sm:block">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-gray-100 dark:border-white/10"><tr>
                        @foreach (array_filter([
                            'product' => 'Product', 'unit' => 'Unit', 'qty' => 'Qty sold', 'avg_price' => 'Avg price',
                            'avg_cost' => $seesCost ? 'Avg unit cost' : null, 'sales' => 'Sales', 'cost' => $seesCost ? 'Cost' : null,
                            'profit' => $seesProfit ? 'Profit' : null, 'margin' => $seesProfit ? 'Margin' : null,
                        ]) as $col => $label)
                            <th class="{{ $th }} {{ in_array($col, ['product', 'unit']) ? '' : 'text-right' }}">
                                <button type="button" wire:click="sortBy('{{ $col }}')" class="uppercase hover:text-gray-950 dark:hover:text-white">{{ $label }}{{ $sortIcon($col) }}</button>
                            </th>
                        @endforeach
                        @if ($seesProfit)<th class="{{ $th }}">Status</th>@endif
                    </tr></thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                        @forelse ($rows as $r)
                            <tr wire:key="p-{{ $r->product_id }}-{{ md5($r->unit_name) }}"
                                wire:click="drill({{ $r->product_id }}, @js($r->unit_name))"
                                class="cursor-pointer hover:bg-gray-50 dark:hover:bg-white/5">
                                <td class="px-3 py-2 font-medium text-gray-950 dark:text-white">{{ $r->product }}</td>
                                <td class="{{ $td }} text-gray-600 dark:text-gray-300">{{ $r->unit_name }}</td>
                                <td class="{{ $td }} text-right">{{ $qty($r->qty) }}</td>
                                <td class="{{ $td }} text-right">{{ $money($r->avg_price) }}</td>
                                @if ($seesCost)<td class="{{ $td }} text-right">{{ $money($r->avg_cost) }}</td>@endif
                                <td class="{{ $td }} text-right">{{ $money($r->sales) }}</td>
                                @if ($seesCost)<td class="{{ $td }} text-right">{{ $money($r->cost) }}</td>@endif
                                @if ($seesProfit)
                                    <td @class([$td, 'text-right font-semibold', 'text-danger-600 dark:text-danger-400' => $r->profit !== null && $r->profit < 0])>{{ $money($r->profit) }}</td>
                                    <td class="{{ $td }} text-right">{{ $r->margin === null ? '—' : number_format($r->margin, 1).'%' }}</td>
                                    <td class="{{ $td }}">
                                        <span class="inline-flex rounded-md px-2 py-0.5 text-xs font-medium ring-1 {{ $badge[$r->status][1] }}">{{ $badge[$r->status][0] }}</span>
                                        @if ($r->status !== 'no_cost' && $r->no_cost_lines > 0)
                                            <span class="ml-1 text-xs text-gray-400" title="Lines of this product with no cost are left out of its profit">+{{ $r->no_cost_lines }} no cost</span>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="10" class="px-3 py-8 text-center text-gray-500 dark:text-gray-400">Nothing sold matches these filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @include('filament.vendor.pages.partials.sales-profit-pager', ['paginator' => $rows, 'method' => 'goToPage'])
        </div>
        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Every product sold, one row per unit it was sold in. Tap a row to see each sale of it.</p>
    @endif

    {{-- ══ Tab 2: by sale ══════════════════════════════════════════ --}}
    @if ($this->tab === 'sales')
        @if ($seesProfit)
            <div class="mb-3">
                <button type="button" wire:click="toggleLossOnly" @class([
                    'rounded-full px-3 py-1 text-xs font-medium ring-1',
                    'bg-danger-600 text-white ring-danger-600' => $this->lossOnly,
                    'bg-white text-gray-700 ring-gray-950/10 dark:bg-gray-900 dark:text-gray-300 dark:ring-white/10' => ! $this->lossOnly,
                ])>Only receipts with a loss line</button>
            </div>
        @endif

        <div class="rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="divide-y divide-gray-100 dark:divide-white/10 sm:hidden">
                @forelse ($rows as $s)
                    @php $isLoss = $s->profit !== null && $s->profit < 0; @endphp
                    <div wire:key="sm-{{ $s->channel }}-{{ $s->sale_id }}" class="px-4 py-3 text-sm">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                @if ($s->channel === 'pos')
                                    <a href="{{ route('pos.receipt', $s->sale_id) }}" target="_blank" class="font-medium text-primary-600 dark:text-primary-400">{{ $s->receipt }}</a>
                                @else
                                    <span class="font-medium">{{ $s->receipt }}</span> <span class="text-xs text-gray-400">online</span>
                                @endif
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $time($s->sold_at) }} · {{ $cashiers[$s->cashier_id] ?? ($s->channel === 'online' ? 'Online' : '—') }}</p>
                            </div>
                            <div class="shrink-0 text-right">
                                <p class="font-semibold text-gray-950 dark:text-white">{{ $money($s->total) }}</p>
                                @if ($seesProfit)
                                    <p @class(['text-xs font-medium', 'text-danger-600 dark:text-danger-400' => $isLoss, 'text-gray-500 dark:text-gray-400' => ! $isLoss])>profit {{ $money($s->profit) }}</p>
                                @endif
                            </div>
                        </div>
                        <div class="mt-1 flex flex-wrap items-center gap-1 text-xs text-gray-500 dark:text-gray-400">
                            <span>{{ number_format($s->items) }} {{ \Illuminate\Support\Str::plural('item', $s->items) }}</span>
                            @if ($seesCost)<span>· cost {{ $money($s->cost) }}</span>@endif
                            @if ($seesProfit && $s->loss_lines > 0)
                                <span class="inline-flex rounded-md px-1.5 py-0.5 font-medium ring-1 {{ $badge['loss'][1] }}">{{ $s->loss_lines }} loss {{ \Illuminate\Support\Str::plural('line', $s->loss_lines) }}</span>
                            @endif
                            @if ($seesProfit && $s->no_cost_lines > 0)
                                <span class="inline-flex rounded-md px-1.5 py-0.5 font-medium ring-1 {{ $badge['no_cost'][1] }}">{{ $s->no_cost_lines }} no cost</span>
                            @endif
                        </div>
                    </div>
                @empty
                    <p class="px-4 py-8 text-center text-sm text-gray-500 dark:text-gray-400">No receipts match these filters.</p>
                @endforelse
            </div>
            <div class="hidden overflow-x-auto sm:block">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-gray-100 dark:border-white/10"><tr>
                        @foreach (array_filter(['receipt' => 'Receipt', 'sold_at' => 'Time', 'cashier' => 'Cashier', 'items' => 'Items', 'total' => 'Total', 'cost' => $seesCost ? 'Cost' : null, 'profit' => $seesProfit ? 'Profit' : null]) as $col => $label)
                            <th class="{{ $th }} {{ in_array($col, ['items', 'total', 'cost', 'profit']) ? 'text-right' : '' }}">
                                @if ($col === 'cashier'){{ $label }}@else
                                <button type="button" wire:click="sortBy('{{ $col }}')" class="uppercase hover:text-gray-950 dark:hover:text-white">{{ $label }}{{ $sortIcon($col) }}</button>
                                @endif
                            </th>
                        @endforeach
                        @if ($seesProfit)<th class="{{ $th }}"></th>@endif
                    </tr></thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                        @forelse ($rows as $s)
                            <tr wire:key="s-{{ $s->channel }}-{{ $s->sale_id }}">
                                <td class="{{ $td }}">
                                    @if ($s->channel === 'pos')
                                        <a href="{{ route('pos.receipt', $s->sale_id) }}" target="_blank" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $s->receipt }}</a>
                                    @else
                                        <span class="font-medium">{{ $s->receipt }}</span> <span class="text-xs text-gray-400">online</span>
                                    @endif
                                </td>
                                <td class="{{ $td }} text-gray-600 dark:text-gray-300">{{ $time($s->sold_at) }}</td>
                                <td class="{{ $td }} text-gray-600 dark:text-gray-300">{{ $cashiers[$s->cashier_id] ?? ($s->channel === 'online' ? 'Online' : '—') }}</td>
                                <td class="{{ $td }} text-right">{{ number_format($s->items) }}</td>
                                <td class="{{ $td }} text-right">{{ $money($s->total) }}</td>
                                @if ($seesCost)<td class="{{ $td }} text-right">{{ $money($s->cost) }}</td>@endif
                                @if ($seesProfit)
                                    <td @class([$td, 'text-right font-semibold', 'text-danger-600 dark:text-danger-400' => $s->profit !== null && $s->profit < 0])>{{ $money($s->profit) }}</td>
                                    <td class="{{ $td }}">
                                        @if ($s->loss_lines > 0)
                                            <span class="inline-flex rounded-md px-2 py-0.5 text-xs font-medium ring-1 {{ $badge['loss'][1] }}">{{ $s->loss_lines }} loss {{ \Illuminate\Support\Str::plural('line', $s->loss_lines) }}</span>
                                        @endif
                                        @if ($s->no_cost_lines > 0)
                                            <span class="inline-flex rounded-md px-2 py-0.5 text-xs font-medium ring-1 {{ $badge['no_cost'][1] }}">{{ $s->no_cost_lines }} no cost</span>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="8" class="px-3 py-8 text-center text-gray-500 dark:text-gray-400">No receipts match these filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @include('filament.vendor.pages.partials.sales-profit-pager', ['paginator' => $rows, 'method' => 'goToPage'])
        </div>
    @endif

    {{-- ══ Tab 3: price check ══════════════════════════════════════ --}}
    @if ($this->tab === 'price_check')
        <p class="mb-3 text-sm text-gray-600 dark:text-gray-300">
            Units that would sell at or below cost <strong>right now</strong>, at today's cost price, and products with no cost price. Fix these before the next sale.
        </p>
        <div class="rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="divide-y divide-gray-100 dark:divide-white/10 sm:hidden">
                @forelse ($rows as $r)
                    <div wire:key="cm-{{ $r['product_id'] }}-{{ md5($r['unit'].$r['price_type']) }}" class="px-4 py-3 text-sm">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="font-medium text-gray-950 dark:text-white">{{ $r['product'] }}</p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $r['unit'] }}@if ($r['price_type'] !== 'retail') ({{ $r['price_type'] }})@endif · last bought {{ $r['last_purchase'] ? $time($r['last_purchase'], 'd M Y') : '—' }}</p>
                            </div>
                            @if ($editable[$r['product_id']] ?? false)
                                <x-filament::button size="xs" tag="a" :href="\App\Filament\Vendor\Resources\Products\ProductResource::getUrl('edit', ['record' => $r['product_id']])" target="_blank">Edit price</x-filament::button>
                            @endif
                        </div>
                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">
                            Cost {{ $r['cost'] === null ? 'none' : $money($r['cost']) }} · price {{ $money($r['price']) }}
                            @if ($r['difference'] !== null) · <span class="font-semibold text-danger-600 dark:text-danger-400">{{ $money($r['difference']) }}</span> @endif
                        </p>
                    </div>
                @empty
                    <p class="px-4 py-8 text-center text-sm text-gray-500 dark:text-gray-400">Every unit sells above cost, and every product has a cost.</p>
                @endforelse
            </div>
            <div class="hidden overflow-x-auto sm:block">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-gray-100 dark:border-white/10"><tr>
                        <th class="{{ $th }}">Product</th><th class="{{ $th }}">Unit</th><th class="{{ $th }} text-right">Cost</th>
                        <th class="{{ $th }} text-right">Price</th><th class="{{ $th }} text-right">Difference</th>
                        <th class="{{ $th }}">Last purchase</th><th class="{{ $th }}"></th>
                    </tr></thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                        @forelse ($rows as $r)
                            <tr wire:key="c-{{ $r['product_id'] }}-{{ md5($r['unit'].$r['price_type']) }}">
                                <td class="px-3 py-2 font-medium text-gray-950 dark:text-white">{{ $r['product'] }}</td>
                                <td class="{{ $td }} text-gray-600 dark:text-gray-300">{{ $r['unit'] }}@if ($r['price_type'] !== 'retail') <span class="text-xs text-gray-400">({{ $r['price_type'] }})</span>@endif</td>
                                <td class="{{ $td }} text-right">{{ $r['cost'] === null ? 'No cost' : $money($r['cost']) }}</td>
                                <td class="{{ $td }} text-right">{{ $money($r['price']) }}</td>
                                <td @class([$td, 'text-right font-semibold', 'text-danger-600 dark:text-danger-400' => $r['difference'] !== null])>{{ $r['difference'] === null ? '—' : $money($r['difference']) }}</td>
                                <td class="{{ $td }} text-gray-600 dark:text-gray-300">{{ $r['last_purchase'] ? $time($r['last_purchase'], 'd M Y') : '—' }}</td>
                                <td class="{{ $td }} text-right">
                                    @if ($editable[$r['product_id']] ?? false)
                                        <x-filament::button size="xs" tag="a" :href="\App\Filament\Vendor\Resources\Products\ProductResource::getUrl('edit', ['record' => $r['product_id']])" target="_blank">Edit price</x-filament::button>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-3 py-8 text-center text-gray-500 dark:text-gray-400">Every unit sells above cost, and every product has a cost.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @include('filament.vendor.pages.partials.sales-profit-pager', ['paginator' => $rows, 'method' => 'goToPage'])
        </div>
    @endif

    {{-- ══ Tab 4: price changes ════════════════════════════════════ --}}
    @if ($this->tab === 'price_changes')
        <p class="mb-3 text-sm text-gray-600 dark:text-gray-300">
            Cost and selling price changes in this period, from purchases, edits, the price page and imports.
            @if ($seesCost) Highlighted: the cost went up but a unit's selling price was not changed after it. @endif
        </p>
        @php $change = fn ($old, $new) => ($old === null && $new === null) ? '—' : $money($old).' → '.$money($new); @endphp
        <div class="rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="divide-y divide-gray-100 dark:divide-white/10 sm:hidden">
                @forelse ($rows as $h)
                    @php $missing = $flags[$h->id] ?? null; @endphp
                    <div wire:key="hm-{{ $h->id }}" @class(['px-4 py-3 text-sm', 'bg-danger-50 dark:bg-danger-400/10' => $missing])>
                        <div class="flex items-start justify-between gap-3">
                            <p class="min-w-0 font-medium text-gray-950 dark:text-white">{{ $h->product?->name }} <span class="font-normal text-gray-500 dark:text-gray-400">· {{ $h->unit_name }}</span></p>
                            <p class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $time($h->changed_at) }}</p>
                        </div>
                        <div class="mt-1 space-y-0.5 text-xs text-gray-600 dark:text-gray-300">
                            @if ($seesCost && $h->cost_changed)<p>Cost {{ $change($h->old_cost, $h->new_cost) }}</p>@endif
                            @if ((float) $h->old_price !== (float) $h->new_price)<p>Price {{ $change($h->old_price, $h->new_price) }}</p>@endif
                            @if ((float) $h->old_wholesale_price !== (float) $h->new_wholesale_price)<p>Wholesale {{ $change($h->old_wholesale_price, $h->new_wholesale_price) }}</p>@endif
                            <p class="text-gray-500 dark:text-gray-400">{{ str_replace('_', ' ', ucfirst($h->source)) }}@if ($h->reference) {{ $h->reference }}@endif · {{ $h->user?->name ?? '—' }}</p>
                            @if ($missing)<p class="font-medium text-danger-700 dark:text-danger-400">Cost went up; not repriced since: {{ implode(', ', $missing) }}</p>@endif
                        </div>
                    </div>
                @empty
                    <p class="px-4 py-8 text-center text-sm text-gray-500 dark:text-gray-400">No price changes in this period.</p>
                @endforelse
            </div>
            <div class="hidden overflow-x-auto sm:block">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-gray-100 dark:border-white/10"><tr>
                        <th class="{{ $th }}">When</th><th class="{{ $th }}">Product</th><th class="{{ $th }}">Unit</th>
                        @if ($seesCost)<th class="{{ $th }}">Cost</th>@endif
                        <th class="{{ $th }}">Price</th><th class="{{ $th }}">Wholesale</th>
                        <th class="{{ $th }}">By</th><th class="{{ $th }}">Source</th>
                    </tr></thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                        @forelse ($rows as $h)
                            @php $missing = $flags[$h->id] ?? null; @endphp
                            <tr wire:key="h-{{ $h->id }}" @class(['bg-danger-50 dark:bg-danger-400/10' => $missing])>
                                <td class="{{ $td }} text-gray-600 dark:text-gray-300">{{ $time($h->changed_at) }}</td>
                                <td class="px-3 py-2 font-medium text-gray-950 dark:text-white">
                                    {{ $h->product?->name }}
                                    @if ($missing)<span class="block text-xs font-normal text-danger-700 dark:text-danger-400">Cost went up; not repriced since: {{ implode(', ', $missing) }}</span>@endif
                                </td>
                                <td class="{{ $td }} text-gray-600 dark:text-gray-300">{{ $h->unit_name }}</td>
                                @if ($seesCost)<td class="{{ $td }}">{{ $h->cost_changed ? $change($h->old_cost, $h->new_cost) : '—' }}</td>@endif
                                <td class="{{ $td }}">{{ (float) $h->old_price !== (float) $h->new_price ? $change($h->old_price, $h->new_price) : '—' }}</td>
                                <td class="{{ $td }}">{{ (float) $h->old_wholesale_price !== (float) $h->new_wholesale_price ? $change($h->old_wholesale_price, $h->new_wholesale_price) : '—' }}</td>
                                <td class="{{ $td }} text-gray-600 dark:text-gray-300">{{ $h->user?->name ?? '—' }}</td>
                                <td class="{{ $td }} text-gray-600 dark:text-gray-300">{{ str_replace('_', ' ', ucfirst($h->source)) }}@if ($h->reference) <span class="text-xs text-gray-400">{{ $h->reference }}</span>@endif</td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="px-3 py-8 text-center text-gray-500 dark:text-gray-400">No price changes in this period. Changes are recorded from the day this report was added.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @include('filament.vendor.pages.partials.sales-profit-pager', ['paginator' => $rows, 'method' => 'goToPage'])
        </div>
    @endif

    </div>
</x-filament-panels::page>
