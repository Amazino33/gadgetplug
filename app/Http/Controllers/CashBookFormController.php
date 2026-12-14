<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Store;
use App\Services\Auth\StorePermission;
use App\Services\Statements\StatementPeriod;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A blank A4 form for copying a month of the paper cash book: one line per
 * day, with spaces for the amount, who handed it over, who took it and a
 * signature.
 *
 * Deliberately blank of every system figure — no expected cash, no takings.
 * Staff copy from the book only; showing what the system expects would turn
 * copying into agreeing. The monthly statement compares the two afterwards.
 */
class CashBookFormController extends Controller
{
    public function __invoke(Request $request, Store $store, string $month)
    {
        $user = $request->user();

        // Branch-level: the same people who may type the book in, at this
        // branch. The owner always may.
        if (! StorePermission::allows($user, (int) $store->vendor_id, (int) $store->id, 'record_past_handovers')) {
            throw new AccessDeniedHttpException('You are not permitted to copy the cash book at this branch.');
        }

        try {
            $period = StatementPeriod::month($month);
        } catch (\Throwable) {
            throw new NotFoundHttpException('Pick a month like 2026-11.');
        }

        $store->loadMissing('vendor:id,name');

        return Pdf::loadView('cash.book-form', [
            'store' => $store,
            'period' => $period,
            'days' => $period->days(),
        ])
            ->setPaper('a4', 'portrait')
            ->download('cash-book-'.$store->id.'-'.$month.'.pdf');
    }
}
