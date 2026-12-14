<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cash handed from whoever took it to whoever is responsible for it next.
 *
 * The amount never changes once submitted. A handover the receiver disagrees
 * with is disputed, not corrected — what each person said at the time is the
 * record, and reconciling it is a conversation between two named people rather
 * than an edit.
 */
class CashSubmission extends Model
{
    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:2',
        'expected_amount' => 'decimal:2',
        'disputed_amount' => 'decimal:2',
        'confirmed_at' => 'datetime',
        'disputed_at' => 'datetime',
        'resolved_at' => 'datetime',
        'handed_at' => 'datetime',
    ];

    /** Recorded at the moment of the handover; the receiver answers for it. */
    public const SOURCE_LIVE = 'live';

    /**
     * Copied in later from the paper cash book. Nobody was asked to confirm it
     * at the time, so only the owner answers for it, and it has no expected
     * figure: the book is copied blind and the statement compares afterwards.
     */
    public const SOURCE_BACKFILL = 'backfill';

    /** Handed over, not yet acknowledged by the person named as receiving it. */
    public const STATUS_PENDING = 'pending';

    /** The receiver says they got this. Both names are now on it. */
    public const STATUS_CONFIRMED = 'confirmed';

    /** The receiver says otherwise. The money is contested, not settled. */
    public const STATUS_DISPUTED = 'disputed';

    /** The disagreement was talked through and somebody recorded the outcome. */
    public const STATUS_RESOLVED = 'resolved';

    /** The claimed amount was accepted after all — the submitter was right. */
    public const OUTCOME_ACCEPTED = 'accepted';

    /** The difference is the submitter's to answer for, and now sits on them. */
    public const OUTCOME_CHARGED = 'charged';

    /** The business absorbs the difference; nobody is asked to pay it. */
    public const OUTCOME_WRITTEN_OFF = 'written_off';

    /**
     * What this handover actually put into the business's hands.
     *
     * Claimed while nobody disagrees; the receiver's figure once a dispute has
     * been settled against the submitter. A handover copied from the cash book
     * counts for nothing until the owner confirms it: nobody stood there and
     * vouched for it when it was typed in. Written as SQL rather than PHP so the
     * drawer balance stays one query — see scopeAgainstBalance.
     */
    public const EFFECTIVE_AMOUNT_SQL = "
        CASE
            WHEN status = 'pending' AND source = 'backfill' THEN 0
            WHEN status IN ('pending', 'confirmed') THEN amount
            WHEN status = 'resolved' AND resolution_outcome = 'accepted' THEN amount
            WHEN status = 'resolved' THEN COALESCE(disputed_amount, 0)
            ELSE 0
        END
    ";

    protected static function booted(): void
    {
        // When the cash changed hands. A live handover changed hands as it was
        // recorded; only a backfill says otherwise, and it always says so.
        static::creating(function (self $submission) {
            $submission->handed_at ??= $submission->created_at ?? now();
            $submission->source ??= self::SOURCE_LIVE;
        });

        static::created(function (self $submission) {
            $submission->updateQuietly([
                'reference' => 'GP-CASH-'.str_pad((string) $submission->id, 5, '0', STR_PAD_LEFT),
            ]);
        });
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** Who typed a backfill in. Null on a live handover. */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** The owner who confirmed or disputed a backfill. */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isBackfill(): bool
    {
        return $this->source === self::SOURCE_BACKFILL;
    }

    /** The receiver's name as the record has it: an account, or as the book wrote it. */
    public function receiverName(): ?string
    {
        return $this->receiver?->name ?? $this->handed_to_name;
    }

    /**
     * What the handover was short by, or over by if positive.
     *
     * Derived from two columns that never change, so it cannot drift from them.
     * Null for a handover copied from the book, which has no expected figure.
     */
    public function variance(): ?float
    {
        if ($this->expected_amount === null) {
            return null;
        }

        return round((float) $this->amount - (float) $this->expected_amount, 2);
    }

    public function isShort(): bool
    {
        return ($this->variance() ?? 0) < 0;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isDisputed(): bool
    {
        return $this->status === self::STATUS_DISPUTED;
    }

    public function isResolved(): bool
    {
        return $this->status === self::STATUS_RESOLVED;
    }

    /** What the two parties disagree about, as a positive figure. */
    public function disputedGap(): float
    {
        return round((float) $this->amount - (float) ($this->disputed_amount ?? 0), 2);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /**
     * Handovers that have left the submitter's hands.
     *
     * A disputed one is deliberately absent: if the receiver says it never
     * arrived, the money is still the submitter's to account for, and letting a
     * dispute reduce their balance would make denying receipt the easiest way
     * to clear it.
     */
    public function scopeAgainstBalance(Builder $query): Builder
    {
        return $query->whereIn('status', [
            self::STATUS_PENDING,
            self::STATUS_CONFIRMED,
            // A settled dispute counts again, but only for what was agreed to
            // have arrived. While it is still contested it counts for nothing,
            // so denying receipt can never be the easy way to clear a balance.
            self::STATUS_RESOLVED,
        ])
            // A live handover counts while pending because the receiver was
            // standing there. One copied from the cash book waits for the
            // owner: typing a book line in must not be a way to clear a balance.
            ->where(fn (Builder $q) => $q
                ->where('status', '!=', self::STATUS_PENDING)
                ->orWhere('source', '!=', self::SOURCE_BACKFILL));
    }

    public function scopeBackfilled(Builder $query): Builder
    {
        return $query->where('source', self::SOURCE_BACKFILL);
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->where('source', self::SOURCE_LIVE);
    }

    /** Handovers whose cash changed hands inside the window. */
    public function scopeHandedBetween(Builder $query, \DateTimeInterface $from, \DateTimeInterface $to): Builder
    {
        return $query->whereBetween('handed_at', [$from, $to]);
    }

    public function scopeForVendor(Builder $query, int $vendorId): Builder
    {
        return $query->where('vendor_id', $vendorId);
    }
}
