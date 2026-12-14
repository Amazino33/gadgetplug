<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Days the owner opened for copying handovers in from the paper cash book,
 * on days the branch was already recording handovers live.
 *
 * from_date and to_date are Lagos days. The window is open until open_until,
 * or until the owner closes it early.
 */
class CashBackfillWindow extends Model
{
    protected $guarded = [];

    protected $casts = [
        'from_date' => 'date:Y-m-d',
        'to_date' => 'date:Y-m-d',
        'open_until' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null && $this->open_until->isFuture();
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('closed_at')->where('open_until', '>', now());
    }

    public function covers(string $date): bool
    {
        return $date >= $this->from_date->format('Y-m-d') && $date <= $this->to_date->format('Y-m-d');
    }
}
