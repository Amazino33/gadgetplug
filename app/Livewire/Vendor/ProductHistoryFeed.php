<?php

namespace App\Livewire\Vendor;

use App\Filament\Vendor\Resources\Products\ProductResource;
use App\Filament\Vendor\Resources\Products\Schemas\ProductForm;
use App\Models\Product;
use App\Services\Products\ProductHistory;
use App\Support\Quantity;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The History tab on a product's page: every stock movement, edit, price
 * change and barcode change, newest first. See ProductHistory for the sources.
 *
 * The shop, the product and whether cost may be shown are fixed when the tab
 * first loads, from the page the person was allowed to open.
 */
class ProductHistoryFeed extends Component
{
    #[Locked]
    public int $productId;

    #[Locked]
    public int $vendorId;

    #[Locked]
    public bool $withCost = false;

    #[Locked]
    public bool $halves = false;

    public string $filter = 'all';

    /** @var list<array<string, mixed>> */
    public array $entries = [];

    public ?string $next = null;

    public function mount(int $productId): void
    {
        $product = ProductResource::getEloquentQuery()->whereKey($productId)->firstOrFail();

        abort_unless(ProductResource::canView($product), 403);

        $this->productId = $product->id;
        $this->vendorId = (int) $product->vendor_id;
        $this->withCost = ProductForm::canSeeCostPrice();
        $this->halves = Quantity::allowsHalves(filament()->getTenant());

        $this->load();
    }

    public function setFilter(string $filter): void
    {
        $this->filter = array_key_exists($filter, ProductHistory::FILTERS) ? $filter : 'all';
        $this->entries = [];
        $this->next = null;
        $this->load();
    }

    public function loadMore(): void
    {
        if ($this->next !== null) {
            $this->load($this->next);
        }
    }

    private function load(?string $before = null): void
    {
        $product = Product::withoutGlobalScopes()
            ->where('vendor_id', $this->vendorId)
            ->findOrFail($this->productId);

        $page = (new ProductHistory($product, $this->withCost, $this->halves))->page($this->filter, $before);
        $tz = config('reporting.timezone', 'Africa/Lagos');

        foreach ($page['entries'] as $entry) {
            /** @var Carbon $at */
            $at = $entry['at']->copy()->setTimezone($tz);
            unset($entry['at']);

            $this->entries[] = $entry + [
                'day'  => $at->format('Y-m-d'),
                'time' => $at->format('g:i a'),
            ];
        }

        $this->next = $page['next'];
    }

    public function dayLabel(string $day): string
    {
        $tz = config('reporting.timezone', 'Africa/Lagos');
        $date = Carbon::parse($day, $tz);
        $today = now($tz)->startOfDay();

        return match (true) {
            $date->isSameDay($today)              => 'Today',
            $date->isSameDay($today->copy()->subDay()) => 'Yesterday',
            default                               => $date->format('D j M Y'),
        };
    }

    public function placeholder(): string
    {
        return '<div class="space-y-3 p-2">'
            . str_repeat('<div class="h-12 animate-pulse rounded-lg bg-gray-100 dark:bg-white/5"></div>', 4)
            . '</div>';
    }

    public function render()
    {
        return view('livewire.vendor.product-history-feed', [
            'filters' => ProductHistory::FILTERS,
            'days'    => collect($this->entries)->groupBy('day'),
        ]);
    }
}
