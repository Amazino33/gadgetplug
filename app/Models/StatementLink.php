<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One send of a finalised statement, and the link it carried.
 *
 * The log of who sent what to whom is never edited: only the send's outcome
 * (once, when the channel answers), the revocation, and the open counter may
 * be written after the row exists. Rows are never deleted.
 */
class StatementLink extends Model
{
    protected $table = 'monthly_statement_links';

    protected $guarded = [];

    public const EXPIRES_DAYS = 14;

    private const MUTABLE = [
        'send_status', 'delivery_message_id', 'revoked_at', 'revoked_by',
        'open_count', 'last_opened_at', 'updated_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'last_opened_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $row) {
            $changed = array_diff(array_keys($row->getDirty()), self::MUTABLE);

            if ($changed !== []) {
                throw new LogicException('The send log is not edited; '.implode(', ', $changed).' cannot change.');
            }
        });

        static::deleting(fn () => throw new LogicException('The send log is never deleted.'));
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isLive(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired();
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(FinalisedStatement::class, 'monthly_statement_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }
}
