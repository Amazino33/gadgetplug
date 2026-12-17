<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One day a schedule ran: what it added, to which stock take. Unique per schedule and day. */
class StockTakeScheduleRun extends Model
{
    protected $guarded = [];

    protected $casts = ['run_on' => 'date:Y-m-d', 'is_catch_up' => 'boolean'];

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(StockTakeSchedule::class, 'stock_take_schedule_id')->withTrashed();
    }

    public function stockTake(): BelongsTo
    {
        return $this->belongsTo(StockTake::class);
    }
}
