<x-filament-panels::page>
    {{--
        All Products lives in the browser (resources/js/admin-products-list.js):
        the first rows come with the page, every vendor's products follow in
        the background, and from then on the tiles, filters, search, sorting and
        paging never wait on the server. wire:ignore keeps Livewire from
        re-drawing it; a saved photo or name tells it to refresh (products-changed).
    --}}
    <div wire:ignore
        x-data="adminProductsList(@js($this->getListConfig()))"
        x-on:products-changed.window="refreshNow()"
        class="space-y-4">

        {{-- ── Tiles: every number is also a filter ───────────────────────── --}}
        <div class="grid grid-cols-1 gap-3 lg:grid-cols-3">
            @foreach ([
                'photos' => ['Photos', 'heroicon-o-photo'],
                'online' => ['On the storefront', 'heroicon-o-globe-alt'],
                'links'  => ['VendorLink', 'heroicon-o-link'],
            ] as $group => [$title, $icon])
                <section class="rounded-xl border border-gray-200 bg-white p-3 dark:border-white/10 dark:bg-gray-900" aria-label="{{ $title }}">
                    <h3 class="mb-2 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wider text-gray-500">
                        <x-dynamic-component :component="$icon" class="h-4 w-4"/> {{ $title }}
                    </h3>
                    <div class="flex flex-wrap gap-1.5">
                        <template x-for="[key, t] in Object.entries(tiles).filter(([, t]) => t.group === '{{ $group }}')" :key="key">
                            <button type="button" x-on:click="pickTile(key)"
                                :aria-pressed="tile === key || (key === 'total' && !tile)"
                                :class="tile === key
                                    ? 'border-primary-500 bg-primary-50 ring-1 ring-primary-500 dark:bg-primary-500/10'
                                    : 'border-gray-200 hover:border-gray-300 hover:bg-gray-50 dark:border-white/10 dark:hover:bg-white/5'"
                                class="flex min-w-[6.5rem] flex-1 flex-col items-start rounded-lg border px-3 py-2 text-left transition">
                                <span class="text-xs text-gray-500 dark:text-gray-400" x-text="t.label"></span>
                                <span x-show="loaded" class="text-lg font-bold"
                                    :class="{
                                        'text-emerald-600 dark:text-emerald-400': t.tone === 'green' && t.count > 0,
                                        'text-amber-600 dark:text-amber-400': t.tone === 'amber' && t.count > 0,
                                        'text-red-600 dark:text-red-400': t.tone === 'red' && t.count > 0,
                                        'text-gray-900 dark:text-white': !t.tone || t.count === 0,
                                    }"
                                    x-text="count(t.count)"></span>
                                <span x-show="!loaded" class="gp-shimmer mt-1 block h-5 w-14"></span>
                            </button>
                        </template>
                    </div>
                </section>
            @endforeach
        </div>

        {{-- ── Toolbar ──────────────────────────────────────────────────────── --}}
        <div class="space-y-3 rounded-xl border border-gray-200 bg-white p-3 dark:border-white/10 dark:bg-gray-900">
            <div class="flex flex-col gap-2 2xl:flex-row 2xl:items-center">
                <div class="relative w-full min-w-[16rem] 2xl:max-w-md 2xl:flex-1">
                    <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3">
                        <x-heroicon-o-magnifying-glass class="h-4 w-4 text-gray-400"/>
                    </div>
                    <input type="search" x-model.debounce.150ms="search"
                        aria-label="Search products"
                        placeholder="Search name, online name, brand, SKU, barcode or shop…"
                        class="w-full rounded-lg border border-gray-300 bg-gray-50 py-2 pl-9 pr-3 text-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-800">
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    {{-- Vendor: a searchable list with how many products each has. --}}
                    <div class="relative" x-on:click.outside="vendorOpen = false" x-on:keydown.escape="vendorOpen = false">
                        <button type="button" x-on:click="vendorOpen = !vendorOpen; vendorOpen && $nextTick(() => $refs.vendorSearch.focus())"
                            :aria-expanded="vendorOpen" aria-haspopup="listbox"
                            :class="vendor ? 'border-primary-500 ring-1 ring-primary-500' : 'border-gray-300 dark:border-gray-700'"
                            class="inline-flex max-w-[16rem] items-center gap-1.5 rounded-lg border bg-gray-50 px-3 py-2 text-sm dark:bg-gray-800">
                            <x-heroicon-o-building-storefront class="h-4 w-4 shrink-0 text-gray-400"/>
                            <span class="truncate" x-text="vendorLabel"></span>
                            <x-heroicon-m-chevron-down class="h-4 w-4 shrink-0 text-gray-400"/>
                        </button>
                        <div x-show="vendorOpen" x-transition x-cloak
                            class="absolute left-0 z-30 mt-1 w-72 rounded-lg border border-gray-200 bg-white p-2 shadow-lg dark:border-white/10 dark:bg-gray-900">
                            <input type="search" x-ref="vendorSearch" x-model="vendorQuery" placeholder="Find a vendor…" aria-label="Find a vendor"
                                class="mb-1 w-full rounded-md border border-gray-300 bg-gray-50 px-2 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-800">
                            <ul class="max-h-72 overflow-y-auto" role="listbox" aria-label="Vendors">
                                <li>
                                    <button type="button" x-on:click="pickVendor('')" :class="!vendor && 'bg-primary-50 dark:bg-primary-500/10'"
                                        class="flex w-full items-center justify-between rounded px-2 py-1.5 text-left text-sm hover:bg-gray-50 dark:hover:bg-white/5">
                                        <span class="font-medium">All vendors</span>
                                    </button>
                                </li>
                                <template x-for="v in vendorOptions" :key="v.id">
                                    <li>
                                        <button type="button" x-on:click="pickVendor(v.id)" :class="String(vendor) === String(v.id) && 'bg-primary-50 dark:bg-primary-500/10'"
                                            class="flex w-full items-center justify-between gap-2 rounded px-2 py-1.5 text-left text-sm hover:bg-gray-50 dark:hover:bg-white/5">
                                            <span class="truncate" x-text="v.name"></span>
                                            <span class="shrink-0 text-xs text-gray-400" x-text="count(v.n)"></span>
                                        </button>
                                    </li>
                                </template>
                                <li x-show="vendorOptions.length === 0" class="px-2 py-2 text-sm text-gray-400">No vendor matches.</li>
                            </ul>
                        </div>
                    </div>

                    <select x-model="category" aria-label="Filter by category" class="max-w-[12rem] rounded-lg border border-gray-300 bg-gray-50 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-800">
                        <option value="">All categories</option>
                        <option value="none">No category</option>
                        <template x-for="[id, name] in Object.entries(categories).sort((a, b) => a[1].localeCompare(b[1]))" :key="id">
                            <option :value="id" x-text="name" :selected="String(category) === String(id)"></option>
                        </template>
                    </select>

                    <select x-model="status" aria-label="Filter by status" class="rounded-lg border border-gray-300 bg-gray-50 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-800">
                        <option value="">All statuses</option>
                        <option value="published">Published</option>
                        <option value="draft">Draft</option>
                        <option value="archived">Archived</option>
                    </select>

                    <select x-model="sort" aria-label="Sort" class="rounded-lg border border-gray-300 bg-gray-50 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-800">
                        <template x-for="[key, label] in Object.entries(sorts)" :key="key">
                            <option :value="key" x-text="label" :selected="sort === key"></option>
                        </template>
                    </select>

                    <select x-model.number="perPage" aria-label="Rows per page" class="rounded-lg border border-gray-300 bg-gray-50 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-800">
                        <template x-for="n in pageSizes" :key="n">
                            <option :value="n" x-text="n + ' per page'" :selected="perPage === n"></option>
                        </template>
                    </select>

                    <div class="inline-flex overflow-hidden rounded-lg border border-gray-300 dark:border-gray-700" role="group" aria-label="View">
                        <button type="button" x-on:click="display = 'table'" :aria-pressed="display === 'table'"
                            :class="display === 'table' ? 'bg-primary-500 text-white' : 'bg-gray-50 text-gray-700 hover:bg-gray-100 dark:bg-gray-800 dark:text-gray-200'"
                            class="inline-flex items-center gap-1 px-3 py-2 text-sm font-medium">
                            <x-heroicon-o-table-cells class="h-4 w-4"/> Table
                        </button>
                        <button type="button" x-on:click="display = 'grid'" :aria-pressed="display === 'grid'"
                            :class="display === 'grid' ? 'bg-primary-500 text-white' : 'bg-gray-50 text-gray-700 hover:bg-gray-100 dark:bg-gray-800 dark:text-gray-200'"
                            class="inline-flex items-center gap-1 border-l border-gray-300 px-3 py-2 text-sm font-medium dark:border-gray-700">
                            <x-heroicon-o-squares-2x2 class="h-4 w-4"/> Photos
                        </button>
                    </div>

                    <div class="relative" x-show="display === 'table' && !narrow" x-on:click.outside="columnsOpen = false">
                        <button type="button" x-on:click="columnsOpen = !columnsOpen" :aria-expanded="columnsOpen"
                            class="inline-flex items-center gap-1 rounded-lg border border-gray-300 bg-gray-50 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-100 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200">
                            <x-heroicon-o-view-columns class="h-4 w-4"/> Columns
                        </button>
                        <div x-show="columnsOpen" x-transition x-cloak class="absolute right-0 z-20 mt-1 w-56 rounded-lg border border-gray-200 bg-white p-2 shadow-lg dark:border-white/10 dark:bg-gray-900">
                            <template x-for="[key, label] in Object.entries(optionalColumns).filter(([k]) => k !== 'overrides' || cfg.can.commission)" :key="key">
                                <label class="flex cursor-pointer items-center gap-2 rounded px-2 py-1.5 text-sm hover:bg-gray-50 dark:hover:bg-white/5">
                                    <input type="checkbox" :checked="has(key)" x-on:change="toggleColumn(key)" class="rounded border-gray-300 text-primary-600 focus:ring-primary-500">
                                    <span x-text="label"></span>
                                </label>
                            </template>
                        </div>
                    </div>
                </div>
            </div>

            {{-- What is showing, and what is still loading --}}
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                <span data-range class="font-semibold text-gray-700 dark:text-gray-200" x-text="loaded ? rangeText : 'Showing the first ' + count(Math.min(total, pageRows.length)) + ' of ' + count(total)"></span>
                <span x-show="focus" x-cloak class="inline-flex items-center gap-1 rounded-full bg-primary-50 px-2 py-0.5 font-semibold text-primary-700 dark:bg-primary-500/10 dark:text-primary-400">
                    <span x-text="'Product #' + focus"></span>
                    <button type="button" x-on:click="focus = null" aria-label="Show all products">✕</button>
                </span>
                <button type="button" x-show="filtered" x-cloak x-on:click="clearFilters()" class="font-semibold text-primary-600 hover:underline">Clear filters</button>
                <span x-show="!loaded && !failed" x-cloak class="inline-flex items-center gap-1.5">
                    <span class="gp-shimmer inline-block h-2 w-16"></span>
                    Getting all <span x-text="count(total)"></span> products ready…
                </span>
                <span x-show="loaded && loading" x-cloak class="inline-flex items-center gap-1 text-gray-400">
                    <span class="gp-shimmer inline-block h-1.5 w-8"></span> checking for changes
                </span>
                <span x-show="failed" x-cloak class="font-semibold text-red-600">Could not load the full list. <button type="button" class="underline" x-on:click="refreshNow()">Try again</button></span>
            </div>
        </div>

        {{-- ── Waiting for the whole list (a filter set before it arrived) ──── --}}
        <div x-show="waitingForAll" x-cloak class="space-y-2 rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900" aria-live="polite">
            <p class="text-sm text-gray-500">Getting all products ready, so the filter covers every one of them…</p>
            <template x-for="i in 8" :key="i">
                <div class="flex items-center gap-3 py-2">
                    <div class="gp-shimmer h-11 w-11"></div>
                    <div class="flex-1 space-y-2"><div class="gp-shimmer h-3 w-2/5"></div><div class="gp-shimmer h-2.5 w-1/4"></div></div>
                    <div class="gp-shimmer h-3 w-20"></div>
                    <div class="gp-shimmer h-3 w-24"></div>
                </div>
            </template>
        </div>

        <div x-show="!waitingForAll">
            {{-- Drawn by the script in one go (drawRows); clicks handled here once for every row. --}}
            <div x-ref="rows" x-on:click="onRowsClick($event)">
                {{-- Until the script starts: a skeleton the size of the first page. --}}
                <div class="space-y-2 rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                    @for ($i = 0; $i < 8; $i++)
                        <div class="flex items-center gap-3 py-2">
                            <div class="gp-shimmer h-11 w-11"></div>
                            <div class="flex-1 space-y-2"><div class="gp-shimmer h-3 w-2/5"></div><div class="gp-shimmer h-2.5 w-1/4"></div></div>
                            <div class="gp-shimmer h-3 w-20"></div>
                        </div>
                    @endfor
                </div>
            </div>

            <div x-show="pageRows.length === 0" x-cloak class="rounded-xl border border-dashed border-gray-300 py-12 text-center dark:border-white/10">
                <p class="text-sm text-gray-500" x-text="filtered ? 'No products match these filters.' : 'No products yet.'"></p>
                <button type="button" x-show="filtered" x-on:click="clearFilters()" class="mt-2 text-sm font-semibold text-primary-600 hover:underline">Clear filters</button>
            </div>

            {{-- ── Pages ────────────────────────────────────────────────────── --}}
            <nav x-show="pages > 1" x-cloak class="mt-4 flex flex-wrap items-center justify-between gap-2" aria-label="Pages">
                <span class="text-sm text-gray-500" x-text="rangeText"></span>
                <div class="flex flex-wrap items-center gap-1">
                    <button type="button" x-on:click="page = Math.max(1, page - 1)" :disabled="page === 1"
                        class="rounded-lg px-3 py-1.5 text-sm font-medium text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 disabled:opacity-40 dark:text-gray-200 dark:ring-gray-700">‹ Prev</button>
                    <template x-for="p in pageList" :key="p">
                        <button type="button" x-on:click="typeof p === 'number' && (page = p)" :disabled="typeof p !== 'number'"
                            :class="p === page ? 'bg-primary-500 text-white ring-primary-500' : 'text-gray-700 ring-gray-300 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-700'"
                            class="min-w-[2.25rem] rounded-lg px-2 py-1.5 text-sm font-medium ring-1" x-text="typeof p === 'number' ? p : '…'"></button>
                    </template>
                    <button type="button" x-on:click="page = Math.min(pages, page + 1)" :disabled="page === pages"
                        class="rounded-lg px-3 py-1.5 text-sm font-medium text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 disabled:opacity-40 dark:text-gray-200 dark:ring-gray-700">Next ›</button>
                </div>
            </nav>
        </div>
    </div>

    {{-- The list is not a Filament table, so the page layout does not output
         action modals by itself: without this, Manage images and Online name
         would mount with nowhere to show. --}}
    <x-filament-actions::modals />
</x-filament-panels::page>
