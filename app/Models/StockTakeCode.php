<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A staff member's 6-digit counting code (hashed) for one shop. Unlike a
 * counter, the person keeps their panel; a session started with the code
 * opens only the Stock Take app (ConfineCountingCodeSession).
 */
class StockTakeCode extends Model
{
    protected $guarded = [];

    protected $hidden = ['code_hash'];

    protected $casts = [
        'locked_until' => 'datetime',
        'last_signed_in_at' => 'datetime',
    ];

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }
}
