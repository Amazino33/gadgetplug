<x-filament-panels::page>
    {{ $this->form }}

    @php $statement = $this->statement(); @endphp

    @if (! $statement)
        <div class="mt-6 rounded-xl bg-warning-50 p-4 text-sm text-warning-800 ring-1 ring-warning-600/20 dark:bg-warning-400/10 dark:text-warning-300">
            Pick a branch and a period to see its statement.
        </div>
    @else
        @include('filament.vendor.statements.finalised-copies')

        <div class="mt-6">
            @include('filament.vendor.statements.monthly-draft', ['s' => $statement, 'countFromHealth' => $this->countFromHealth()])
        </div>
    @endif
</x-filament-panels::page>
