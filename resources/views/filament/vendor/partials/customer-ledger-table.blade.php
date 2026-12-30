{{-- One customer's ledger as a statement, oldest first, with the balance after every line.
     Shared by Customer Debts and the Account tab of the customer profile. --}}
{{-- Scrolls inside itself so a long statement never pushes the page
     sideways on a phone at the counter. --}}
<div class="overflow-x-auto">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-left text-gray-500 dark:text-gray-400 border-b border-gray-200 dark:border-gray-700">
                <th class="py-2 pr-4 font-medium">Date</th>
                <th class="py-2 pr-4 font-medium">What</th>
                <th class="py-2 pr-4 font-medium">Staff</th>
                <th class="py-2 pr-4 font-medium">Store</th>
                <th class="py-2 pr-4 font-medium text-right">Amount</th>
                <th class="py-2 font-medium text-right">Balance after</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($history as $line)
                @php($entry = $line['entry'])
                <tr class="border-b border-gray-100 dark:border-gray-800 last:border-0">
                    <td class="py-2 pr-4 whitespace-nowrap text-gray-700 dark:text-gray-300">
                        {{ $entry->occurred_at->format('d M Y') }}
                    </td>
                    <td class="py-2 pr-4 text-gray-700 dark:text-gray-300">
                        <span @class([
                            'inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium',
                            'bg-danger-50 text-danger-700 dark:bg-danger-950 dark:text-danger-400' => $entry->isCharge(),
                            'bg-success-50 text-success-700 dark:bg-success-950 dark:text-success-400' => $entry->isPayment(),
                            'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300' => $entry->isWriteoff(),
                        ])>
                            {{ $entry->isCharge() ? 'Credit sale' : ($entry->isPayment() ? 'Payment' : 'Written off') }}
                        </span>
                        @if ($entry->description)
                            <div class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ $entry->description }}</div>
                        @endif
                    </td>
                    <td class="py-2 pr-4 text-gray-600 dark:text-gray-400 whitespace-nowrap">
                        {{ $entry->creator?->name ?? '—' }}
                    </td>
                    <td class="py-2 pr-4 text-gray-600 dark:text-gray-400 whitespace-nowrap">
                        {{ $entry->store?->name ?? '—' }}
                    </td>
                    <td @class([
                        'py-2 pr-4 text-right whitespace-nowrap font-medium',
                        'text-danger-600 dark:text-danger-400' => $entry->isCharge(),
                        'text-success-600 dark:text-success-400' => ! $entry->isCharge(),
                    ])>
                        {{ $entry->isCharge() ? '+' : '−' }}₦{{ number_format(abs((float) $entry->amount), 2) }}
                    </td>
                    <td class="py-2 text-right whitespace-nowrap font-bold text-gray-900 dark:text-white">
                        ₦{{ number_format($line['running'], 2) }}
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
