<x-filament-widgets::widget>
    @if ($label)
        <div role="alert" class="mb-3 flex items-center gap-3 rounded-xl bg-red-600 px-4 py-3 text-white">
            <x-filament::icon icon="heroicon-s-exclamation-circle" class="h-6 w-6 shrink-0" />
            <div>
                <p class="font-bold">{{ $label }}</p>
                <p class="text-sm">Goods were sold on credit with nobody named. Say who owes for each one.</p>
            </div>
        </div>

        {{ $this->table }}
    @endif
</x-filament-widgets::widget>
