@php
    /** @var \App\Models\PosSyncRejection $rejection */
    $payload = $rejection->payload ?? [];
    $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
    $payments = is_array($payload['payments'] ?? null) ? $payload['payments'] : [];
    $money = fn ($value) => is_numeric($value) ? '₦'.number_format((float) $value, 2) : '—';
@endphp

<div class="space-y-4 text-sm">
    <div class="rounded-lg bg-warning-50 p-3 text-warning-800 dark:bg-warning-950 dark:text-warning-300">
        {{ $rejection->reason ?: 'No reason was given.' }}
    </div>

    <dl class="grid grid-cols-2 gap-x-4 gap-y-1 text-gray-700 dark:text-gray-300">
        <dt class="text-gray-500">Paid by</dt><dd>{{ $payload['payment_method'] ?? '—' }}</dd>
        <dt class="text-gray-500">Total</dt><dd>{{ $money($payload['total'] ?? null) }}</dd>
        <dt class="text-gray-500">Customer id</dt><dd>{{ $payload['customer_id'] ?? '—' }}</dd>
        <dt class="text-gray-500">Till's sale id</dt><dd class="break-all">{{ $rejection->offline_id }}</dd>
        <dt class="text-gray-500">Address / browser</dt><dd class="break-all">{{ $rejection->ip_address ?? '—' }} · {{ \Illuminate\Support\Str::limit($rejection->user_agent ?? '—', 60) }}</dd>
    </dl>

    <table class="w-full text-left">
        <thead class="text-xs uppercase text-gray-500">
            <tr><th class="py-1 pr-2">Item</th><th class="py-1 pr-2">Qty</th><th class="py-1 pr-2">Price</th></tr>
        </thead>
        <tbody>
            @forelse ($items as $item)
                <tr class="border-t border-gray-100 dark:border-gray-800">
                    <td class="py-1 pr-2">{{ $item['product_name'] ?? ('Product #'.($item['product_id'] ?? '?')) }}</td>
                    <td class="py-1 pr-2">{{ $item['unit_qty'] ?? $item['quantity'] ?? '—' }} {{ $item['unit_name'] ?? '' }}</td>
                    <td class="py-1 pr-2">{{ $money($item['unit_price'] ?? null) }}</td>
                </tr>
            @empty
                <tr><td colspan="3" class="py-1 text-gray-500">The till sent no items.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if ($payments !== [])
        <div>
            <div class="text-xs uppercase text-gray-500">Payments</div>
            @foreach ($payments as $payment)
                <div>{{ $payment['method'] ?? '—' }} · {{ $money($payment['amount'] ?? null) }}</div>
            @endforeach
        </div>
    @endif
</div>
