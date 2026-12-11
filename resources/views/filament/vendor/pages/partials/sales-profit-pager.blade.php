{{-- Simple pager for the Sales & Profit tables: works the same on a phone. --}}
@if ($paginator->lastPage() > 1)
    <div class="flex items-center justify-between gap-3 border-t border-gray-100 px-3 py-2 text-sm dark:border-white/10">
        <x-filament::button size="xs" color="gray" :disabled="$paginator->onFirstPage()" wire:click="{{ $method }}({{ $paginator->currentPage() - 1 }})">Previous</x-filament::button>
        <span class="text-gray-500 dark:text-gray-400">Page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }} · {{ number_format($paginator->total()) }} rows</span>
        <x-filament::button size="xs" color="gray" :disabled="! $paginator->hasMorePages()" wire:click="{{ $method }}({{ $paginator->currentPage() + 1 }})">Next</x-filament::button>
    </div>
@endif
