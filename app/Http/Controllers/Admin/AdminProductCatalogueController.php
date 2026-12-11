<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\Products\ProductResource;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Products\AdminProductCatalogue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Every vendor's products, for the admin All Products page to keep in the
 * browser (see AdminProductCatalogue). With ?v= the page asks "has anything
 * changed since this version?" and gets {same: true} when nothing has.
 *
 * The same people as All Products: whoever may view the catalogue (super-admin,
 * catalogue editor). The commission and discount overrides only for those who
 * may see them.
 */
class AdminProductCatalogueController extends Controller
{
    public function __invoke(Request $request, AdminProductCatalogue $catalogue): Response|JsonResponse
    {
        abort_unless($request->user() && Gate::forUser($request->user())->allows('viewCatalogue', Product::class), 403);

        $version = $catalogue->version();
        if ($request->query('v') === $version) {
            return response()->json(['same' => true, 'v' => $version]);
        }

        // Sent as cached: encoding 20,000 rows again on every visit was most of the wait.
        return response($catalogue->json(ProductResource::canSeeCost()), 200, [
            'Content-Type'  => 'application/json',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
