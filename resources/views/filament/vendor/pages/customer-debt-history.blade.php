<x-filament-panels::page>
    {{-- The three figures the whole page resolves to, before the detail. --}}
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <x-filament::section>
            <div class="text-sm text-gray-500 dark:text-gray-400">Sold on credit</div>
            <div class="text-2xl font-bold text-gray-900 dark:text-white">
                ₦{{ number_format($summary['charged'], 2) }}
            </div>
        </x-filament::section>

        <x-filament::section>
            <div class="text-sm text-gray-500 dark:text-gray-400">Paid</div>
            <div class="text-2xl font-bold text-success-600 dark:text-success-400">
                ₦{{ number_format($summary['paid'], 2) }}
            </div>
            {{-- Split, because a voided credit sale and a forgiven debt are
                 both stored as write-offs but mean very different things. --}}
            @if (($summary['written_off_voided_sale'] ?? 0) > 0)
                <div class="text-xs text-gray-500 dark:text-gray-400 mt-1">
                    Plus ₦{{ number_format($summary['written_off_voided_sale'], 2) }} cancelled by voided or returned sales
                </div>
            @endif
            @if (($summary['written_off_bad_debt'] ?? 0) > 0)
                <div class="text-xs text-gray-500 dark:text-gray-400 mt-1">
                    Plus ₦{{ number_format($summary['written_off_bad_debt'], 2) }} written off as bad debt
                </div>
            @endif
        </x-filament::section>

        <x-filament::section>
            <div class="text-sm text-gray-500 dark:text-gray-400">Still owing</div>
            <div class="text-2xl font-bold {{ $summary['outstanding'] > 0 ? 'text-danger-600 dark:text-danger-400' : 'text-gray-900 dark:text-white' }}">
                ₦{{ number_format($summary['outstanding'], 2) }}
            </div>
            @if ($summary['outstanding'] < 0)
                {{-- Say it plainly rather than showing a negative and letting
                     somebody chase a customer who is actually in credit. --}}
                <div class="text-xs text-success-600 dark:text-success-400 mt-1">
                    In credit — the store owes them ₦{{ number_format(abs($summary['outstanding']), 2) }}
                </div>
            @endif
        </x-filament::section>
    </div>

    @if ($customer->shop_location || $customer->address || $customer->notes)
        <x-filament::section heading="Where to find them" collapsible collapsed>
            <div class="space-y-1 text-sm text-gray-700 dark:text-gray-300">
                @if ($customer->shop_location)
                    <div><span class="text-gray-500 dark:text-gray-400">Shop:</span> {{ $customer->shop_location }}</div>
                @endif
                @if ($customer->address)
                    <div><span class="text-gray-500 dark:text-gray-400">Address:</span> {{ $customer->address }}</div>
                @endif
                @if ($customer->notes)
                    <div class="pt-1 text-gray-600 dark:text-gray-400">{{ $customer->notes }}</div>
                @endif
            </div>
        </x-filament::section>
    @endif

    <x-filament::section heading="History">
        @if ($history->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">Nothing on this customer's account yet.</p>
        @else
            @include('filament.vendor.partials.customer-ledger-table', ['history' => $history])
        @endif
    </x-filament::section>
</x-filament-panels::page>
