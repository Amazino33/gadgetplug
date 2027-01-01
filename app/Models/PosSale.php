<?php

namespace App\Models;

use App\Support\Pos\PaymentLine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use LogicException;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class PosSale extends Model
{
    use LogsActivity;

    protected $guarded = [];

    /**
     * Open only while a reversal is being recorded.
     *
     * Every figure the reconciliation produces is a sum over these rows, so a
     * sale that can be edited after the fact makes the shortage it would have
     * shown disappear with it. The status column stays, because most of the
     * codebase reads it, but it is a mirror of pos_sale_reversals now — the
     * reversal is written first and this is what lets its mirror through.
     */
    private static bool $reversalMirrorOpen = false;

    /** Open only while a sale that named nobody is being given its customer. */
    private static bool $namingCustomer = false;

    /**
     * Columns that may still be stamped after the sale is rung.
     *
     * None of them is part of what was sold, what it was worth, or how it was
     * paid for, so none can move a figure on a settlement statement. The loyalty
     * stamp is set by the customer themselves opening their own receipt, long
     * after the sale — refusing it would break that for the sake of a rule about
     * money it does not touch.
     */
    private const STAMPABLE_AFTER_SALE = ['loyalty_claimed_at'];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'vat_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'amount_tendered' => 'decimal:2',
        'change_given' => 'decimal:2',
        'synced' => 'boolean',
        'synced_at' => 'datetime',
        'completed_at' => 'datetime',
        'client_recorded_at' => 'datetime',
        'loyalty_claimed_at' => 'datetime',
    ];

    /**
     * Every sale gets the token its customer-facing copy is addressed by.
     *
     * Set here rather than at the call site so offline sales replayed through
     * the sync endpoint, and any future path that creates a sale, all get one —
     * a receipt printed without a token would carry a QR leading nowhere.
     */
    protected static function booted(): void
    {
        static::creating(function (self $sale) {
            if (blank($sale->public_token)) {
                $sale->public_token = static::generatePublicToken();
            }
        });

        static::updating(function (self $sale) {
            // array_values because array_diff keeps the original keys, and a
            // dirty set that happened to list updated_at first would otherwise
            // leave ['status'] sitting at index 1 and fail the check below.
            $changing = array_values(array_diff(array_keys($sale->getDirty()), ['updated_at']));

            if ($changing === []) {
                return;
            }

            // A reversal has just been recorded and is bringing the mirror into
            // line with it. Nothing else may ride along on that write.
            if (self::$reversalMirrorOpen && $changing === ['status']) {
                return;
            }

            // Who a credit sale was for, filled in once. Never changed from one
            // person to another: that would move a debt with no record of it.
            if (self::$namingCustomer && $changing === ['customer_id'] && $sale->getOriginal('customer_id') === null) {
                return;
            }

            if (array_diff($changing, self::STAMPABLE_AFTER_SALE) === []) {
                return;
            }

            throw new LogicException(sprintf(
                'A rung sale is never edited (tried to change: %s). Record a reversal against it instead.',
                implode(', ', $changing) ?: 'nothing',
            ));
        });

        static::deleting(function (self $sale) {
            throw new LogicException('A rung sale is never deleted. Void it, so the withdrawal is on the record.');
        });
    }

    /**
     * Let a reversal bring the status mirror into line with itself.
     *
     * Intentionally awkward to reach: the only legitimate caller is
     * RecordSaleReversalAction, which writes the reversal row first. Anything
     * else changing a sale's status is the thing this guard exists to stop.
     *
     * @internal
     */
    public static function mirroringReversal(callable $callback): mixed
    {
        self::$reversalMirrorOpen = true;

        try {
            return $callback();
        } finally {
            self::$reversalMirrorOpen = false;
        }
    }

    /**
     * Let AssignDebtToCustomerAction name the customer of a sale that has none.
     *
     * @internal
     */
    public static function namingCustomer(callable $callback): mixed
    {
        self::$namingCustomer = true;

        try {
            return $callback();
        } finally {
            self::$namingCustomer = false;
        }
    }

    /**
     * Whether a token has the shape generatePublicToken() makes: 16 letters and
     * digits. The till mints its own, so the server checks rather than trusts.
     */
    public static function isValidPublicToken(mixed $token): bool
    {
        return is_string($token) && preg_match('/\A[A-Za-z0-9]{16}\z/', $token) === 1;
    }

    public static function generatePublicToken(): string
    {
        do {
            $token = Str::random(16);
        } while (static::where('public_token', $token)->exists());

        return $token;
    }

    /**
     * How long a replay may still be matched by reference alone, for a sale
     * saved before offline_id was stored. A till that missed a response retries
     * within minutes, or on its next sync; a fortnight covers a till left
     * offline for a long stretch. After that the fallback simply stops applying,
     * so the 8-character reference can never again swallow a new sale.
     */
    public const LEGACY_REPLAY_DAYS = 14;

    /** The short label a checkout id used to be matched on, now display only. */
    public static function legacyReference(string $offlineId): string
    {
        return 'POS-'.strtoupper(substr(md5($offlineId), 0, 8));
    }

    /**
     * The display reference for a new sale.
     *
     * Derived from the checkout id where that label is free, so references keep
     * their familiar shape. When another sale — any vendor's — already holds it,
     * a random one is taken instead: the reference no longer identifies a
     * checkout, so a collision only means a different label.
     */
    public static function referenceFor(?string $offlineId): string
    {
        $reference = $offlineId !== null ? static::legacyReference($offlineId) : null;

        while ($reference === null || static::where('reference', $reference)->exists()) {
            $reference = 'POS-'.strtoupper(Str::random(8));
        }

        return $reference;
    }

    /**
     * The sale this checkout already made for this vendor, if any.
     *
     * Matched on the full checkout id, never on the reference. Sales saved
     * before the id was stored are found by their reference instead, but only
     * this vendor's and only recent ones — see LEGACY_REPLAY_DAYS.
     */
    public static function findReplay(int $vendorId, string $offlineId): ?self
    {
        return static::where('vendor_id', $vendorId)->where('offline_id', $offlineId)->first()
            ?? static::where('vendor_id', $vendorId)
                ->whereNull('offline_id')
                ->where('reference', static::legacyReference($offlineId))
                ->where('created_at', '>=', now()->subDays(self::LEGACY_REPLAY_DAYS))
                ->first();
    }

    /** The address a customer's QR opens. Null until the sale is saved. */
    public function publicUrl(): ?string
    {
        return $this->public_token ? route('receipt.public', $this->public_token) : null;
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(PosSession::class, 'pos_session_id');
    }

    /**
     * The branch that rang the sale.
     *
     * Nullable: sales predating multi-store were backfilled to the vendor's
     * default store by migration, but the column stays nullable, so anything
     * reading this must cope with none.
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function customer(): BelongsTo
    {
        // A deleted customer is still who this was for.
        return $this->belongsTo(PosCustomer::class, 'customer_id')->withTrashed();
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'discount_approved_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PosSaleItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PosSalePayment::class);
    }

    /**
     * Cash-up corrections aimed at this sale.
     *
     * The flag is these rows existing, not a column here. A sale rung on the
     * wrong tender keeps saying exactly what it was rung as — rewriting it would
     * destroy the only honest record of what happened at the counter — so the
     * correction sits beside it and "needs correcting" is derived, the same way
     * every balance in this codebase is.
     */
    public function correctionFlags(): HasMany
    {
        return $this->hasMany(CashUpRectification::class, 'related_sale_id')
            ->whereIn('kind', CashUpRectification::SALE_CORRECTING_KINDS);
    }

    /** Whether a cash-up has flagged this sale as rung wrongly. */
    public function isFlaggedForCorrection(): bool
    {
        return $this->correctionFlags()->exists();
    }

    /**
     * Every withdrawal recorded against this sale, oldest first.
     *
     * The status column is derived from these. Read them when you need to know
     * why a sale stopped counting, or who decided it should.
     */
    public function reversals(): HasMany
    {
        return $this->hasMany(PosSaleReversal::class)->oldest('id');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(PosReturn::class, 'original_sale_id');
    }

    /**
     * What the status column should say, worked out from the reversals alone.
     *
     * Exists so the mirror can be checked against its source — if these ever
     * disagree, something wrote to the sale outside the reversal path and the
     * reconciliation built on top of it cannot be trusted.
     */
    public function derivedStatus(): string
    {
        $latest = $this->reversals->last() ?? $this->reversals()->latest('id')->first();

        return $latest
            ? PosSaleReversal::STATUS_FOR_TYPE[$latest->type]
            : 'completed';
    }

    public function isVoided(): bool
    {
        return $this->status === 'voided';
    }

    public function isSplit(): bool
    {
        return $this->payment_method === 'split';
    }

    /**
     * How this sale was paid, one line per tender.
     *
     * A sale with pos_sale_payments rows is read off those rows alone; one
     * without — a single-tender sale, on today's tills — gets one line built
     * from its own columns. Never both, so when every sale is given its rows
     * the same money is still counted exactly once.
     *
     * Change comes off cash, because that is the drawer it was handed back
     * from, and only out of what was paid above the total. Split rows add up
     * to everything handed over, so the change comes off them; a row that only
     * records the amount owed has nothing above the total to take it from.
     * Card and transfer are worth the sale total, as CashUpExpectation counts
     * them; cash is tendered less change, as CashDrawer does.
     *
     * Reads the payments relation when it is loaded, so a caller streaming
     * sales eager-loads it once rather than querying per sale.
     *
     * @return list<PaymentLine>
     */
    public function paymentBreakdown(): array
    {
        $payments = $this->relationLoaded('payments') ? $this->payments : $this->payments()->get();

        if ($payments->isEmpty()) {
            $isCash = $this->payment_method === 'cash';
            $received = $isCash ? (float) $this->amount_tendered : (float) $this->total;
            $change = $isCash ? (float) $this->change_given : 0.0;

            return [new PaymentLine(
                method: (string) $this->payment_method,
                amount: round($received - $change, 2),
                received: round($received, 2),
                change: round($change, 2),
                reference: $isCash ? null : $this->bank_transfer_reference,
                fromSale: true,
            )];
        }

        $overpaid = max(0.0, round((float) $payments->sum('amount') - (float) $this->total, 2));
        $change = min((float) $this->change_given, $overpaid);

        return $payments
            ->sortBy('id')
            ->map(function (PosSalePayment $payment) use (&$change) {
                $received = (float) $payment->amount;
                $given = 0.0;

                if ($payment->method === 'cash' && $change > 0) {
                    $given = min($change, $received);
                    $change = round($change - $given, 2);
                }

                return new PaymentLine(
                    method: (string) $payment->method,
                    amount: round($received - $given, 2),
                    received: round($received, 2),
                    change: round($given, 2),
                    reference: $payment->reference,
                    fromSale: false,
                    senderName: $payment->getAttribute('sender_name'),
                );
            })
            ->values()
            ->all();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['reference', 'status', 'total', 'discount_amount', 'discount_type', 'discount_approved_by', 'payment_method', 'cashier_id', 'customer_id'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->setDescriptionForEvent(fn (string $event) => 'Sale '.$event);
    }
}
