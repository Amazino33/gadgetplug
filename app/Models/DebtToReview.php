<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A credit sale nobody is named for. Somebody owes this money and the shop has
 * yet to say who; see AssignDebtToCustomerAction for when it does.
 */
class DebtToReview extends Model
{
    protected $table = 'debts_to_review';

    protected $guarded = [];

    protected $casts = [
        'amount'      => 'decimal:2',
        'assigned_at' => 'datetime',
    ];

    /** Still waiting for a customer. A voided or fully returned sale is owed by nobody. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('assigned_at')
            ->whereHas('sale', fn ($sale) => $sale->whereNotIn('status', ['voided', 'refunded']));
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(PosSale::class, 'pos_sale_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(PosCustomer::class, 'assigned_customer_id')->withTrashed();
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /**
     * What is still owed: the credit given, less that share of anything since
     * brought back. The same sum ReverseCustomerDebtAction::forReturn() posts
     * once there is a customer to post it to.
     */
    public function owed(): float
    {
        $returned = (float) PosReturn::where('original_sale_id', $this->pos_sale_id)->sum('refund_amount');
        $onCredit = min(1.0, (float) $this->amount / max((float) $this->sale->total, 0.01));

        return max(0.0, round((float) $this->amount - $returned * $onCredit, 2));
    }
}
