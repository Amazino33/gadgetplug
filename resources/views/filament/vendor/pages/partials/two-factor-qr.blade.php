@if ($svg)
    <div class="flex flex-col items-center gap-3">
        <div class="rounded-lg bg-white p-3 ring-1 ring-gray-200">
            {!! $svg !!}
        </div>

        <div class="text-center text-xs text-gray-600 dark:text-gray-400">
            <p>Cannot scan? Type this key into the app instead:</p>
            <p class="mt-1 select-all font-mono text-sm tracking-wider text-gray-900 dark:text-white">{{ trim(chunk_split($key, 4, ' ')) }}</p>
        </div>
    </div>
@endif
