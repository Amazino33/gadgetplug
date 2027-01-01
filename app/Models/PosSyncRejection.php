<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Pos\StuckReason;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An offline sale the server refused or failed on (see the migration).
 *
 * Written only by SyncRejectionLog. Nothing here moves money or stock; the row
 * is the server's memory of a sale it did not take, so it can be found again.
 */
class PosSyncRejection extends Model
{
    public const STATUS_REJECTED = 'rejected';

    public const STATUS_ERROR = 'error';

    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
        'total' => 'decimal:2',
        'attempts' => 'integer',
        'sale_completed_at' => 'datetime',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'synced_at' => 'datetime',
    ];

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(PosSale::class, 'pos_sale_id');
    }

    /** Refused and never got in afterwards: a sale still missing from the books. */
    public function scopeOutstanding(Builder $query): Builder
    {
        return $query->whereNull('synced_at');
    }

    /** What puts it right. Null for one refused before the server kept the kind of refusal. */
    public function advice(): ?string
    {
        return $this->code === null ? null : StuckReason::LABELS[StuckReason::known($this->code)][1];
    }

    public function isOutstanding(): bool
    {
        return $this->synced_at === null;
    }
}
