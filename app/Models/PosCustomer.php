<?php

namespace App\Models;

use App\Services\Messaging\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PosCustomer extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    protected $casts = [
        'credit_limit'   => 'decimal:2',
        'points_balance' => 'integer',
        'is_active'      => 'boolean',

        // Present only when loaded through CustomerStats.
        'total_spent'    => 'decimal:2',
        'amount_owed'    => 'decimal:2',
        'visits'         => 'integer',
        'last_visit_at'  => 'datetime',
    ];

    /**
     * The sale statuses that count as the customer having bought something.
     *
     * A partial refund still happened — what came back is taken off through
     * the returns, not by dropping the whole sale. A voided or fully refunded
     * sale never counts.
     */
    public const COUNTED_SALE_STATUSES = ['completed', 'partial_refund'];

    protected static function booted(): void
    {
        // Every way a customer is written — till, panel, import — goes through
        // here, so one person can only ever be stored under one number.
        static::saving(function (self $customer) {
            if ($customer->isDirty('phone')) {
                $customer->phone = self::normalisePhone($customer->phone);
            }
        });
    }

    /**
     * One canonical form per number: 0XXXXXXXXXX for a Nigerian number,
     * +digits for a foreign one, null for nothing at all.
     *
     * Something we cannot read is kept as typed (trimmed) rather than thrown
     * away — losing a number someone wrote down is worse than storing it
     * oddly, and phoneProblem() stops new ones getting in.
     */
    public static function normalisePhone(?string $raw): ?string
    {
        if (blank($raw)) {
            return null;
        }

        if ($local = PhoneNumber::toNigerianLocal($raw)) {
            return $local;
        }

        $digits = preg_replace('/\D/', '', $raw);

        if (str_starts_with(trim($raw), '+') && strlen($digits) >= 8 && strlen($digits) <= 15) {
            return '+'.$digits;
        }

        return trim($raw);
    }

    /** Why this phone cannot be saved, or null when it can. */
    public static function phoneProblem(?string $raw): ?string
    {
        if (blank($raw)) {
            return null;
        }

        $normal = self::normalisePhone($raw);

        if (preg_match('/^0\d{10}$/', $normal) || preg_match('/^\+\d{8,15}$/', $normal)) {
            return null;
        }

        return 'Enter an 11-digit number such as 08031234567, or a foreign number starting with +.';
    }

    /** By part of a name, or of a phone number however it is being typed: 0803, +234 803, 234803. */
    public function scopeMatching(Builder $query, string $typed): void
    {
        $digits = preg_replace('/\D/', '', $typed);

        $query->where(fn (Builder $q) => $q->where('name', 'like', '%'.trim($typed).'%')
            ->when($digits !== '', fn (Builder $q) => $q->orWhere('phone', 'like', "%{$digits}%"))
            ->when(str_starts_with($digits, '234'), fn (Builder $q) => $q->orWhere('phone', 'like', '0'.substr($digits, 3).'%')));
    }

    /** A debt is only worth writing down against someone who can be called about it. */
    public function canOwe(): bool
    {
        return filled($this->name) && filled($this->phone) && self::phoneProblem($this->phone) === null;
    }

    /** The vendor's customer first added on a till under this reference. */
    public static function findByClientRef(int $vendorId, ?string $clientRef): ?self
    {
        if (blank($clientRef)) {
            return null;
        }

        return static::withTrashed()
            ->where('vendor_id', $vendorId)
            ->where('client_ref', $clientRef)
            ->first();
    }

    /** The vendor's customer with this number, whichever way it is written. */
    public static function findByPhone(int $vendorId, ?string $phone, bool $withTrashed = false): ?self
    {
        $normal = self::normalisePhone($phone);

        if ($normal === null) {
            return null;
        }

        return static::query()
            ->when($withTrashed, fn (Builder $q) => $q->withTrashed())
            ->where('vendor_id', $vendorId)
            ->where('phone', $normal)
            ->first();
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(PosSale::class, 'customer_id');
    }

    /** Sales that count towards what this customer has spent. */
    public function countedSales(): HasMany
    {
        return $this->sales()->whereIn('pos_sales.status', self::COUNTED_SALE_STATUSES);
    }

    /** Every charge, payment and write-off ever posted against this customer. */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(PosCustomerLedgerEntry::class, 'pos_customer_id');
    }
}
