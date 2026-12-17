<?php

declare(strict_types=1);

namespace App\Http\Controllers\StockTake;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\Vendor;
use App\Services\StockTake\StockTakeAccess;
use App\Services\StockTake\StockTakeCounters;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;
use Illuminate\View\View;
use App\Services\QrCode;

/**
 * One branch's sign-in QR, to print and stick up (the branch name in large
 * print), or to scan from the screen to start counting. For whoever manages
 * counters at the branch or counts there.
 */
final class StockTakeQrController extends Controller
{
    public function show(Request $request, Vendor $vendor, Store $store, StockTakeCounters $counters): View
    {
        $user = $request->user();

        abort_unless($vendor->hasStockTake() && (int) $store->vendor_id === (int) $vendor->id, 404);
        abort_unless(
            StockTakeAccess::canManageCounters($user, (int) $vendor->id, (int) $store->id)
            || StockTakeAccess::canPerform($user, (int) $vendor->id, (int) $store->id),
            403,
        );

        $url = $counters->storeJoinUrl($store);

        return view('stock-take.branch-qr', [
            'vendor' => $vendor,
            'store' => $store,
            'url' => $url,
            'svg' => new HtmlString(QrCode::svg($url, 360, 1)),
        ]);
    }
}
