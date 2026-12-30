<?php

declare(strict_types=1);

namespace App\Actions\Pos;

use App\Models\DebtToReview;
use App\Models\PosCustomer;
use App\Models\PosReturn;
use App\Models\PosSale;
use App\Models\User;
use App\Services\Pos\CustomerDebtService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Says who a credit sale with no customer was for, and puts it on their account.
 *
 * The sale is named too, so its receipt, a later void and a later return all
 * find the same person. From here on it is an ordinary debt.
 */
class AssignDebtToCustomerAction
{
    public function __construct(
        private readonly ChargeCustomerDebtAction $charge,
        private readonly ReverseCustomerDebtAction $reverse,
        private readonly CustomerDebtService $debts,
    ) {}

    public function execute(DebtToReview $debt, PosCustomer $customer, User $by): void
    {
        if ((int) $customer->vendor_id !== (int) $debt->vendor_id) {
            throw new RuntimeException('That customer is not one of this shop\'s customers.');
        }

        if (! $customer->canOwe()) {
            throw new RuntimeException('Give this customer a name and phone number first, so the debt can be collected.');
        }

        DB::transaction(function () use ($debt, $customer, $by) {
            // Two managers can have the list open, and a void can land meanwhile.
            $debt = DebtToReview::whereKey($debt->id)->lockForUpdate()->firstOrFail();
            $sale = PosSale::whereKey($debt->pos_sale_id)->lockForUpdate()->firstOrFail();

            if ($debt->assigned_at !== null) {
                throw new RuntimeException("This debt was already assigned to {$debt->customer?->name}.");
            }

            if (in_array($sale->status, ['voided', 'refunded'], true)) {
                throw new RuntimeException('This sale has since been voided or returned, so nothing is owed for it.');
            }

            PosSale::namingCustomer(fn () => $sale->update(['customer_id' => $customer->id]));

            $before = $this->debts->outstanding($customer->id);

            // Nothing charged and marked as done would be a debt lost quietly.
            if (! $this->charge->execute($sale)) {
                throw new RuntimeException('This sale has no debt recorded on its payment, so there is nothing to move. Ask Bizac support to look at it.');
            }

            // Goods brought back while nobody was named for them.
            PosReturn::where('original_sale_id', $sale->id)->get()
                ->each(fn (PosReturn $return) => $this->reverse->forReturn($sale, $return));

            $debt->update([
                'assigned_customer_id' => $customer->id,
                'assigned_by'          => $by->id,
                'assigned_at'          => now(),
            ]);

            activity()->causedBy($by)
                ->performedOn($sale)
                ->withProperties([
                    'sale'     => $sale->reference,
                    'customer' => "{$customer->name} ({$customer->phone})",
                    'amount'   => round($this->debts->outstanding($customer->id) - $before, 2),
                ])
                ->tap(function ($activity) use ($sale) {
                    $activity->vendor_id = $sale->vendor_id;
                    $activity->store_id  = $sale->store_id;
                })
                ->log('Debt assigned to a customer');
        });
    }
}
