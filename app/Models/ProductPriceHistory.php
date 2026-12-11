<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One change to a product's cost or selling price. See PriceHistoryRecorder. */
class ProductPriceHistory extends Model
{
    protected $table = 'product_price_history';

    protected $guarded = [];

    protected $casts = [
        'old_cost'            => 'decimal:2',
        'new_cost'            => 'decimal:2',
        'old_price'           => 'decimal:2',
        'new_price'           => 'decimal:2',
        'old_wholesale_price' => 'decimal:2',
        'new_wholesale_price' => 'decimal:2',
        'cost_changed'        => 'boolean',
        'price_changed'       => 'boolean',
        'conversion_factor'   => 'integer',
        'changed_at'          => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
