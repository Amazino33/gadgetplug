<?php

declare(strict_types=1);

namespace App\Services\Customers;

use App\Models\DebtToReview;
use App\Models\PosCustomer;
use App\Models\PosCustomerLedgerEntry;
use App\Models\PosSale;
use Illuminate\Support\Facades\DB;

/**
 * Takes debts off customers called "Unknown customer" and puts them where a
 * manager is asked who they really belong to.
 *
 * The ledger is append-only because its rows say a named person owes money.
 * These name nobody, and an opposing row would read as money forgiven, so they
 * are taken out and the charge is posted afresh to the real customer later.
 * One that somebody has already paid towards is real history and is left.
 */
class UnknownCustomerDebts
{
    /** @return array{moved: int, left: int} */
    public function move(): array
    {
        $moved = $left = 0;
        $saleType = (new PosSale)->getMorphClass();

        $unknown = PosCustomer::withTrashed()
            ->whereRaw('LOWER(TRIM(name)) = ?', ['unknown customer'])
            ->whereHas('ledgerEntries')
            ->with('ledgerEntries')
            ->get();

        foreach ($unknown as $customer) {
            $charges = $customer->ledgerEntries->where('direction', PosCustomerLedgerEntry::DIRECTION_CHARGE);

            // Everything on it must come from a sale: charges, and what voids
            // and returns took back off them.
            if ($customer->ledgerEntries->contains(fn ($entry) => $entry->source_type !== $saleType
                || $entry->direction === PosCustomerLedgerEntry::DIRECTION_PAYMENT)) {
                $left += $charges->count();

                continue;
            }

            DB::transaction(function () use ($customer, $charges, &$moved) {
                foreach ($charges as $charge) {
                    DebtToReview::firstOrCreate(['pos_sale_id' => $charge->source_id], [
                        'vendor_id' => $charge->vendor_id,
                        'store_id'  => $charge->store_id,
                        'amount'    => $charge->amount,
                    ]);
                    $moved++;
                }

                // Past the models on purpose: both refuse this, and rightly, for
                // every other caller.
                DB::table('pos_customer_ledger_entries')->where('pos_customer_id', $customer->id)->delete();
                DB::table('pos_sales')->where('customer_id', $customer->id)
                    ->whereIn('id', $charges->pluck('source_id'))->update(['customer_id' => null]);

                if (! PosSale::where('customer_id', $customer->id)->exists()) {
                    $customer->delete();
                }
            });
        }

        return compact('moved', 'left');
    }
}
