<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A finalised monthly statement: the frozen copy.
 *
 * Append-only. The payload, fingerprint and who finalised it never change once
 * written; the only thing that may ever be stamped on a row afterwards is that
 * a newer version replaced it. Rows are never deleted.
 */
class FinalisedStatement extends Model
{
    protected $table = 'monthly_statements';

    protected $guarded = [];

    public const ROLE_OWNER = 'owner';

    public const ROLE_PLATFORM_ADMIN = 'platform_admin';

    /** The only columns that may change after the row is written. */
    private const MUTABLE = ['replaced_at', 'replaced_by_id', 'updated_at'];

    protected $casts = [
        'period_from' => 'date:Y-m-d',
        'period_to' => 'date:Y-m-d',
        'is_provisional' => 'boolean',
        'finalised_at' => 'datetime',
        'replaced_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $row) {
            $changed = array_diff(array_keys($row->getDirty()), self::MUTABLE);

            if ($changed !== []) {
                throw new LogicException('A finalised statement is frozen; '.implode(', ', $changed).' cannot change.');
            }

            if ($row->getOriginal('replaced_at') !== null) {
                throw new LogicException('A replaced statement stays as it was replaced.');
            }
        });

        static::deleting(fn () => throw new LogicException('A finalised statement is never deleted.'));
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return json_decode($this->payload_json, true, flags: JSON_THROW_ON_ERROR);
    }

    public function isReplaced(): bool
    {
        return $this->replaced_at !== null;
    }

    /** "Finalised by GadgetPlug admin" or "by the owner". */
    public function roleLabel(): string
    {
        return $this->finalised_role === self::ROLE_PLATFORM_ADMIN ? 'GadgetPlug admin' : 'the owner';
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function finaliser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalised_by');
    }

    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_id');
    }

    public function links(): HasMany
    {
        return $this->hasMany(StatementLink::class, 'monthly_statement_id');
    }
}
