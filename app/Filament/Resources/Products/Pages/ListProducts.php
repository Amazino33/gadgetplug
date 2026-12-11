<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use App\Services\Products\AdminProductCatalogue;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * All Products, in the browser (resources/js/admin-products-list.js), like the
 * vendor Products list: the first page comes with the page, every vendor's
 * products follow in the background and are kept on the device, and from then
 * on the tiles, filters, search, sorting and paging never wait on the server.
 *
 * The Filament table (ProductsTable) is still defined but no longer drawn. It
 * is what the row buttons open: "Manage images", "Online name & SEO" and
 * "Commission" are its record actions, mounted from the list by product id,
 * with the same authorization as before.
 */
class ListProducts extends ListRecords
{
    /** Rows sent with the page, so the list shows before the rest arrives. */
    public const FIRST_PAGE = 50;

    protected static string $resource = ProductResource::class;

    protected string $view = 'filament.admin.pages.products-list';

    /** What the list needs to start: where to fetch the rest, what this person may do, the first rows. */
    public function getListConfig(): array
    {
        $user = auth()->user();
        $withOverrides = ProductResource::canSeeCost();
        $catalogue = app(AdminProductCatalogue::class);

        return [
            'catalogueUrl' => route('admin.products.catalogue'),
            'storageKey'   => "bizac.admin-products.{$user->id}",
            'editUrl'      => ProductResource::getUrl('edit', ['record' => '__ID__']),
            'can'          => [
                'photos'     => Gate::allows('updateMedia', new Product),
                'onlineName' => Gate::allows('updateOnlineName', new Product),
                'commission' => $withOverrides,
            ],
            'columns'      => AdminProductCatalogue::COLUMNS,
            'initial'      => [
                'rows'       => $catalogue->rowsFor($catalogue->firstIds(self::FIRST_PAGE), $withOverrides),
                'total'      => DB::table('products')->count(),
                'vendors'    => DB::table('vendors')->orderBy('name')->pluck('name', 'id')->all(),
                'categories' => DB::table('categories')->orderBy('name')->pluck('name', 'id')->all(),
            ],
        ];
    }

    /** A photo or name saved from a row's pop-up: the list fetches the change now. */
    protected function afterActionCalled(Action $action): void
    {
        $this->dispatch('products-changed');
    }
}
