<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A recurring count at one branch, set up by the owner or a manager: what to
 * count, how often, and how many days the staff get. StockTakeSchedules runs
 * it; a run that comes due while the branch has a count open feeds that count.
 */
class StockTakeSchedule extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    public const SCOPE_EVERYTHING = 'everything';
    public const SCOPE_PRODUCTS = 'products';
    public const SCOPE_AISLES = 'aisles';
    public const SCOPE_CATEGORIES = 'categories';

    public const SCOPES = [
        self::SCOPE_EVERYTHING => 'Everything at the branch',
        self::SCOPE_PRODUCTS => 'Chosen products',
        self::SCOPE_AISLES => 'Chosen aisles',
        self::SCOPE_CATEGORIES => 'Chosen categories',
    ];

    public const DAILY = 'daily';
    public const WEEKLY = 'weekly';
    public const MONTHLY = 'monthly';
    public const EVERY_N_DAYS = 'every_n_days';

    public const FREQUENCIES = [
        self::DAILY => 'Every day',
        self::WEEKLY => 'Every week',
        self::MONTHLY => 'Every month',
        self::EVERY_N_DAYS => 'Every few days',
    ];

    protected $casts = [
        'scope_ids' => 'array',
        'starts_on' => 'date:Y-m-d',
        'counts_from' => 'date:Y-m-d',
        'high_value_first' => 'boolean',
        'is_paused' => 'boolean',
        'weekday' => 'integer',
        'month_day' => 'integer',
        'interval_days' => 'integer',
        'window_days' => 'integer',
        'task_size' => 'integer',
    ];

    public const DEFAULT_TASK_SIZE = 25;

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_paused', false);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(StockTakeScheduleRun::class);
    }

    /** "Every Monday", "On the 1st of every month", … */
    public function describe(): string
    {
        $days = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

        return match ($this->frequency) {
            self::DAILY => 'Every day',
            self::WEEKLY => 'Every '.($days[$this->weekday] ?? '?'),
            self::MONTHLY => 'On the '.self::ordinal((int) $this->month_day).' of every month',
            default => 'Every '.$this->interval_days.' days',
        }.' · '.$this->window_days.' day'.($this->window_days === 1 ? '' : 's').' to finish';
    }

    public static function ordinal(int $n): string
    {
        $suffix = in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th');

        return $n.$suffix;
    }
}
