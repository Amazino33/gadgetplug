<x-filament-panels::page>
    {{-- Who they are and what they are worth to the shop, before any detail. --}}
    <x-filament::section>
        <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
            <div class="text-sm text-gray-600 dark:text-gray-400 space-x-2">
                @if ($customer->phone)
                    <a href="tel:{{ $customer->phone }}" class="font-medium text-primary-600 dark:text-primary-400">{{ $customer->phone }}</a>
                @else
                    <span>No phone number</span>
                @endif
                @if ($customer->email)
                    <span>· {{ $customer->email }}</span>
                @endif
                @if ($customer->shop_location)
                    <span>· {{ $customer->shop_location }}</span>
                @endif
            </div>
            <div class="flex items-center gap-2 text-xs">
                @unless ($customer->is_active)
                    <x-filament::badge color="gray">Hidden from the till</x-filament::badge>
                @endunless
                @if ((float) $customer->amount_owed > 0)
                    <x-filament::badge color="danger">Owes ₦{{ number_format((float) $customer->amount_owed, 2) }}</x-filament::badge>
                @endif
            </div>
        </div>

        <dl class="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-5">
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400">Total spent</dt>
                <dd class="text-xl font-bold text-gray-900 dark:text-white">₦{{ number_format((float) $customer->total_spent, 2) }}</dd>
            </div>
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400">Visits</dt>
                <dd class="text-xl font-bold text-gray-900 dark:text-white">{{ number_format($customer->visits) }}</dd>
            </div>
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400">Average basket</dt>
                <dd class="text-xl font-bold text-gray-900 dark:text-white">{{ $average === null ? '—' : '₦'.number_format($average, 2) }}</dd>
            </div>
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400">Last visit</dt>
                <dd class="text-xl font-bold text-gray-900 dark:text-white" title="{{ $customer->last_visit_at?->setTimezone(config('reporting.timezone'))->format('d M Y, H:i') }}">
                    {{ $customer->last_visit_at?->diffForHumans() ?? 'Never' }}
                </dd>
            </div>
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400">Customer since</dt>
                <dd class="text-xl font-bold text-gray-900 dark:text-white">{{ $customer->created_at?->format('M Y') ?? '—' }}</dd>
            </div>
        </dl>

        @if ($customer->address || $customer->notes)
            <div class="mt-4 space-y-1 border-t border-gray-100 pt-3 text-sm text-gray-600 dark:border-gray-800 dark:text-gray-400">
                @if ($customer->address)
                    <div><span class="text-gray-500">Address:</span> {{ $customer->address }}</div>
                @endif
                @if ($customer->notes)
                    <div>{{ $customer->notes }}</div>
                @endif
            </div>
        @endif
    </x-filament::section>

    <x-filament::tabs>
        @foreach ($this->tabs() as $key => $label)
            <x-filament::tabs.item :active="$tab === $key" wire:click="setTab('{{ $key }}')">
                {{ $label }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    @if ($tab === 'purchases')
        <x-filament::section>
            @if ($sales->isEmpty())
                <p class="text-sm text-gray-500 dark:text-gray-400">No purchases yet.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 text-left text-gray-500 dark:border-gray-700 dark:text-gray-400">
                                <th class="py-2 pr-4 font-medium">Date</th>
                                <th class="py-2 pr-4 font-medium">Receipt</th>
                                <th class="hidden py-2 pr-4 font-medium sm:table-cell">Items</th>
                                <th class="hidden py-2 pr-4 font-medium md:table-cell">Paid by</th>
                                <th class="hidden py-2 pr-4 font-medium md:table-cell">Store</th>
                                <th class="py-2 pr-4 text-right font-medium">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($sales as $sale)
                                @php($counted = in_array($sale->status, \App\Models\PosCustomer::COUNTED_SALE_STATUSES, true))
                                <tr @class(['border-b border-gray-100 last:border-0 dark:border-gray-800', 'opacity-60' => ! $counted])>
                                    <td class="whitespace-nowrap py-2 pr-4 text-gray-700 dark:text-gray-300">
                                        {{ ($sale->completed_at ?? $sale->created_at)->setTimezone(config('reporting.timezone'))->format('d M Y, H:i') }}
                                    </td>
                                    <td class="whitespace-nowrap py-2 pr-4">
                                        <a href="{{ route('pos.receipt', $sale) }}" target="_blank" class="font-medium text-primary-600 hover:underline dark:text-primary-400">
                                            {{ $sale->reference }}
                                        </a>
                                        @if ($sale->status !== 'completed')
                                            <x-filament::badge size="sm" :color="$counted ? 'warning' : 'gray'" class="ml-1 inline-flex">
                                                {{ \Illuminate\Support\Str::headline($sale->status) }}
                                            </x-filament::badge>
                                        @endif
                                    </td>
                                    <td class="hidden py-2 pr-4 text-gray-600 dark:text-gray-400 sm:table-cell">{{ $sale->items_count }}</td>
                                    <td class="hidden py-2 pr-4 text-gray-600 dark:text-gray-400 md:table-cell">{{ \Illuminate\Support\Str::headline($sale->payment_method) }}</td>
                                    <td class="hidden py-2 pr-4 text-gray-600 dark:text-gray-400 md:table-cell">{{ $sale->store?->name ?? '—' }}</td>
                                    <td class="whitespace-nowrap py-2 pr-4 text-right font-medium text-gray-900 dark:text-white">
                                        <span @class(['line-through' => ! $counted])>₦{{ number_format((float) $sale->total, 2) }}</span>
                                        @if ($counted && (float) $sale->returned_amount > 0)
                                            <div class="text-xs font-normal text-gray-500">−₦{{ number_format((float) $sale->returned_amount, 2) }} returned</div>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="mt-4">
                    <x-filament::pagination :paginator="$sales" />
                </div>
            @endif
        </x-filament::section>
    @endif

    @if ($tab === 'items')
        <x-filament::section>
            @if ($items->isEmpty())
                <p class="text-sm text-gray-500 dark:text-gray-400">Nothing bought yet.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 text-left text-gray-500 dark:border-gray-700 dark:text-gray-400">
                                <th class="py-2 pr-4 font-medium">Product</th>
                                <th class="py-2 pr-4 text-right font-medium">Qty</th>
                                <th class="hidden py-2 pr-4 text-right font-medium sm:table-cell">Times bought</th>
                                <th class="hidden py-2 pr-4 font-medium md:table-cell">Last bought</th>
                                <th class="py-2 pr-4 text-right font-medium">Spent</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($items as $item)
                                <tr class="border-b border-gray-100 last:border-0 dark:border-gray-800">
                                    <td class="py-2 pr-4 text-gray-700 dark:text-gray-300">{{ $item->product_name }}</td>
                                    <td class="py-2 pr-4 text-right text-gray-700 dark:text-gray-300">{{ number_format((int) $item->quantity) }}</td>
                                    <td class="hidden py-2 pr-4 text-right text-gray-600 dark:text-gray-400 sm:table-cell">{{ $item->times }}</td>
                                    <td class="hidden whitespace-nowrap py-2 pr-4 text-gray-600 dark:text-gray-400 md:table-cell">
                                        {{ $item->last_bought ? \Illuminate\Support\Carbon::parse($item->last_bought)->format('d M Y') : '—' }}
                                    </td>
                                    <td class="whitespace-nowrap py-2 pr-4 text-right font-medium text-gray-900 dark:text-white">₦{{ number_format((float) $item->amount, 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">From completed sales, before any returns.</p>
            @endif
        </x-filament::section>
    @endif

    @if ($tab === 'account')
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <x-filament::section>
                <div class="text-sm text-gray-500 dark:text-gray-400">Sold on credit</div>
                <div class="text-2xl font-bold text-gray-900 dark:text-white">₦{{ number_format($summary['charged'], 2) }}</div>
            </x-filament::section>
            <x-filament::section>
                <div class="text-sm text-gray-500 dark:text-gray-400">Paid</div>
                <div class="text-2xl font-bold text-success-600 dark:text-success-400">₦{{ number_format($summary['paid'], 2) }}</div>
                @if ($summary['written_off'] > 0)
                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">Plus ₦{{ number_format($summary['written_off'], 2) }} written off</div>
                @endif
            </x-filament::section>
            <x-filament::section>
                <div class="text-sm text-gray-500 dark:text-gray-400">Still owing</div>
                <div class="text-2xl font-bold {{ $summary['outstanding'] > 0 ? 'text-danger-600 dark:text-danger-400' : 'text-gray-900 dark:text-white' }}">
                    ₦{{ number_format($summary['outstanding'], 2) }}
                </div>
            </x-filament::section>
        </div>

        <x-filament::section heading="Statement">
            @if ($history->isEmpty())
                <p class="text-sm text-gray-500 dark:text-gray-400">Nothing on this customer's account yet.</p>
            @else
                @include('filament.vendor.partials.customer-ledger-table', ['history' => $history])
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
