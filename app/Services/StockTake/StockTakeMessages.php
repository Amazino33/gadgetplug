<?php

declare(strict_types=1);

namespace App\Services\StockTake;

use App\Filament\Vendor\Resources\ApprovedAdjustments\ApprovedAdjustmentResource;
use App\Filament\Vendor\Resources\Counters\CounterResource;
use App\Filament\Vendor\Resources\StockTakes\StockTakeResource;
use App\Models\DeliveryMessage;
use App\Models\StockTake;
use App\Models\StockTakeResult;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorNotificationSetting;
use App\Services\Messaging\MessagingService;
use App\Services\Messaging\PhoneNumber;
use App\Support\Pos\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Stock Take's WhatsApp messages (Phase 5b).
 *
 *   behind            the day's target not reached by the end of the day →
 *                     staff active at the branch today (signed in or rang a
 *                     sale); nobody active → every staff contact there
 *   overdue           past the end date with products left → approvers
 *   results_waiting   counts waiting for a decision → approvers; again
 *                     after three days if still waiting, or sooner when new
 *                     ones come in
 *   lockout           someone locked out of counting twice in a day → owner
 *   adjustments       approved adjustments, for an owner whose daily
 *                     summary is off (otherwise it is a line in the summary)
 *
 * Approvers: the owner, and staff who run stock takes at the branch. The
 * platform admin never gets these.
 *
 * Volume: at most one per branch (per person, for a lock-out) per type per
 * Lagos day (stock_take_reminders); the lowest lane (P3, behind order
 * messages; a lock-out is P2); and the shop's own daily ceiling across all of
 * them (vendors.stock_take_whatsapp_daily_limit). No figures but counts in
 * any message; every link is a plain one to a page that asks for sign-in.
 */
final class StockTakeMessages
{
    public const BEHIND = 'behind';
    public const OVERDUE = 'overdue';
    public const RESULTS_WAITING = 'results_waiting';
    public const LOCKOUT = 'lockout';
    public const ADJUSTMENTS = 'adjustments';

    /** delivery_messages.template_key per type; config/messaging.php puts them in their lane. */
    public const KEYS = [
        self::BEHIND => 'stock_take_behind',
        self::OVERDUE => 'stock_take_overdue',
        self::RESULTS_WAITING => 'stock_take_results_waiting',
        self::LOCKOUT => 'stock_take_lockout',
        self::ADJUSTMENTS => 'stock_take_adjustments',
    ];

    /** "Behind" is only known once the day is mostly over (Lagos clock). */
    public const BEHIND_FROM_HOUR = 17;

    /** Overdue and waiting reminders start with the working day. */
    public const DAY_FROM_HOUR = 9;

    /** Results still waiting are brought up again after this many days. */
    public const WAITING_AGAIN_DAYS = 3;

    public function __construct(private readonly MessagingService $messaging) {}

    /**
     * The hourly run: every open stock take of every shop with Stock Take on.
     *
     * @return array<string, int>  messages sent per type
     */
    public function run(?CarbonImmutable $now = null, ?int $vendorId = null): array
    {
        $now ??= BusinessDate::now();
        $hour = (int) $now->timezone(BusinessDate::timezone())->format('G');
        $sent = array_fill_keys([self::BEHIND, self::OVERDUE, self::RESULTS_WAITING, self::ADJUSTMENTS], 0);

        if ($hour < self::DAY_FROM_HOUR) {
            return $sent;
        }

        $stockTakes = StockTake::query()
            ->open()
            ->when($vendorId, fn ($query) => $query->where('vendor_id', $vendorId))
            ->whereHas('vendor', fn ($query) => $query->where('stock_take_enabled', true))
            ->with(['store.vendor'])
            ->orderBy('id')
            ->get();

        // Owners with the daily summary off get the approved adjustments of
        // yesterday on their own (once; the summary carries them otherwise).
        Vendor::query()
            ->where('stock_take_enabled', true)
            ->when($vendorId, fn ($query) => $query->whereKey($vendorId))
            ->each(function (Vendor $vendor) use ($now, &$sent) {
                try {
                    $sent[self::ADJUSTMENTS] += $this->adjustmentsAlone($vendor, $now->timezone(BusinessDate::timezone())->subDay()->toDateString());
                } catch (Throwable $e) {
                    Log::warning('Stock take adjustments message failed.', ['vendor_id' => $vendor->id, 'exception' => $e->getMessage()]);
                }
            });

        foreach ($stockTakes as $stockTake) {
            try {
                if ($hour >= self::BEHIND_FROM_HOUR) {
                    $sent[self::BEHIND] += $this->behind($stockTake);
                }

                $sent[self::OVERDUE] += $this->overdue($stockTake);
                $sent[self::RESULTS_WAITING] += $this->resultsWaiting($stockTake);
            } catch (Throwable $e) {
                Log::warning('Stock take reminder failed.', ['stock_take_id' => $stockTake->id, 'exception' => $e->getMessage()]);
            }
        }

        return $sent;
    }

    /** Behind today's target → staff. */
    public function behind(StockTake $stockTake): int
    {
        if (! $stockTake->tasks()->exists()) {
            return 0;
        }

        $target = StockTakeTarget::for($stockTake);

        if ($target['status'] !== 'behind') {
            return 0;
        }

        $store = $stockTake->store;
        $people = self::activeToday($store);
        $people = $people->isNotEmpty() ? $people : self::staffAt($store);

        $body = "*Stock count — {$store->name}*\n"
            ."{$target['done_today']} of {$target['target_today']} products counted today. "
            ."{$target['remaining']} left, to finish by ".CarbonImmutable::parse($target['ends_on'])->format('D j M').".\n\n"
            ."Count on your phone:\n".route('stock-take.index', ['vendor' => $store->vendor->slug]);

        return $this->once($store, self::BEHIND, 'store:'.$store->id, $stockTake, fn () => $this->send($store->vendor, self::numbers($people), self::BEHIND, $body, 'staff'));
    }

    /** Past the end with products left → approvers. */
    public function overdue(StockTake $stockTake): int
    {
        if (! $stockTake->tasks()->exists()) {
            return 0;
        }

        $target = StockTakeTarget::for($stockTake);

        if ($target['status'] !== 'overdue') {
            return 0;
        }

        $store = $stockTake->store;
        $body = "*Stock count overdue — {$store->name}*\n"
            ."It was due by ".CarbonImmutable::parse($target['ends_on'])->format('D j M')
            ." and {$target['remaining']} product(s) are still to count.\n\n"
            ."Open it here:\n".StockTakeResource::appUrl($stockTake);

        return $this->once($store, self::OVERDUE, 'store:'.$store->id, $stockTake, fn () => $this->send($store->vendor, self::approverNumbers($store), self::OVERDUE, $body, 'approver'));
    }

    /**
     * Counts waiting for a decision → approvers. Once when they come in; then
     * again only after three days, or when more come in after the last one.
     */
    public function resultsWaiting(StockTake $stockTake): int
    {
        $pending = StockTakeResult::query()->where('stock_take_id', $stockTake->id)->pending();
        $count = (clone $pending)->count();

        if ($count === 0) {
            return 0;
        }

        $store = $stockTake->store;
        $last = DB::table('stock_take_reminders')
            ->where('store_id', $store->id)
            ->where('type', self::RESULTS_WAITING)
            ->max('created_at');

        if ($last !== null) {
            $lastAt = CarbonImmutable::parse($last, 'UTC');
            $newer = (clone $pending)->where('created_at', '>', $lastAt)->exists();

            if (! $newer && $lastAt->greaterThan(now()->subDays(self::WAITING_AGAIN_DAYS))) {
                return 0;
            }
        }

        $body = "*Stock count results waiting — {$store->name}*\n"
            ."{$count} count(s) are waiting for a decision.\n\n"
            ."Open them here:\n".StockTakeResource::appUrl($stockTake);

        return $this->once($store, self::RESULTS_WAITING, 'store:'.$store->id, $stockTake, fn () => $this->send($store->vendor, self::approverNumbers($store), self::RESULTS_WAITING, $body, 'approver'));
    }

    /**
     * Someone was just locked out of counting. On their second lock-out of
     * the Lagos day, the owner is told (once that day).
     */
    public function lockedOut(Vendor $vendor, ?Store $store, User $user): int
    {
        $from = BusinessDate::boundsFor(BusinessDate::today())[0];

        $lockouts = DB::table('activity_log')
            ->where('log_name', 'stock_take_sign_in')
            ->where('created_at', '>=', $from)
            ->where('properties->user_id', $user->id)
            ->where('properties->kind', 'locked out')
            ->count();

        if ($lockouts < 2) {
            return 0;
        }

        $body = '*Counting code lock-out — '.($store?->name ?? $vendor->name)."*\n"
            ."{$user->name} has been locked out of Stock Take twice today after wrong counting codes. "
            ."If that was not them, give them a new code:\n"
            .CounterResource::getUrl('index', tenant: $vendor, panel: 'vendor');

        return $this->once($store, self::LOCKOUT, 'user:'.$user->id, null, fn () => $this->send($vendor, self::numbers(collect(), self::ownerNumber($vendor)), self::LOCKOUT, $body, 'owner'), $vendor);
    }

    /** lockedOut(), never in the way of the sign-in that triggered it. */
    public function lockedOutSafely(Vendor $vendor, ?Store $store, User $user): void
    {
        try {
            $this->lockedOut($vendor, $store, $user);
        } catch (Throwable $e) {
            Log::warning('Stock take lock-out alert failed.', ['user_id' => $user->id, 'exception' => $e->getMessage()]);
        }
    }

    /**
     * The approved adjustments of a Lagos day, for the owner: how many, and
     * their net value at cost. Null when there were none.
     *
     * @return array{count: int, net_value: float, line: string}|null
     */
    public static function adjustmentsOn(Vendor $vendor, string $day): ?array
    {
        [$from, $to] = BusinessDate::boundsFor($day);

        $rows = StockTakeResult::query()
            ->where('vendor_id', $vendor->id)
            ->where('status', StockTakeResult::STATUS_APPROVED)
            ->whereBetween('approved_at', [$from, $to])
            ->where(fn ($query) => $query->where('applied_adjustment_qty', '!=', 0)->orWhere('writeoff_value', '>', 0))
            ->get(['applied_adjustment_qty', 'unit_cost', 'writeoff_value']);

        if ($rows->isEmpty()) {
            return null;
        }

        $net = round($rows->sum(fn ($r) => (float) ($r->applied_adjustment_qty ?? 0) * (float) ($r->unit_cost ?? 0) - (float) ($r->writeoff_value ?? 0)), 2);
        $words = $net < 0 ? 'net shortfall' : ($net > 0 ? 'net overage' : 'net');

        return [
            'count' => $rows->count(),
            'net_value' => $net,
            'line' => "{$rows->count()} stock count adjustment(s) approved, {$words} ₦".number_format(abs($net), 2).".\nSee them here:\n"
                .ApprovedAdjustmentResource::getUrl('index', tenant: $vendor, panel: 'vendor'),
        ];
    }

    /** For an owner whose daily summary is off: the adjustments line on its own. */
    public function adjustmentsAlone(Vendor $vendor, string $day): int
    {
        $settings = VendorNotificationSetting::forVendor($vendor);

        if ($settings->notify_daily_summary) {
            return 0;
        }

        $summary = self::adjustmentsOn($vendor, $day);

        if ($summary === null) {
            return 0;
        }

        $body = '*Stock counts — '.CarbonImmutable::parse($day)->format('D j M Y')."*\n".$summary['line'];

        return $this->once(null, self::ADJUSTMENTS, 'vendor:'.$vendor->id.':'.$day, null, fn () => $this->send($vendor, self::numbers(collect(), self::ownerNumber($vendor)), self::ADJUSTMENTS, $body, 'owner'), $vendor);
    }

    // ── Who ──────────────────────────────────────────────────────────────

    /**
     * The branch's staff: members of the shop who work there (not the owner,
     * not the platform admin).
     *
     * @return Collection<int, User>
     */
    public static function staffAt(Store $store): Collection
    {
        $vendor = $store->vendor;

        return $vendor->users()->get()
            ->reject(fn (User $user) => $vendor->isOwner($user) || $user->isSuperAdmin())
            ->filter(fn (User $user) => StockTakeAccess::reachesBranch($user, (int) $vendor->id, (int) $store->id))
            ->values();
    }

    /**
     * Staff who were at the branch today: seen in the panel there, or rang a
     * sale there.
     *
     * @return Collection<int, User>
     */
    public static function activeToday(Store $store): Collection
    {
        $from = BusinessDate::boundsFor(BusinessDate::today())[0];

        $seen = DB::table('store_user')
            ->where('store_id', $store->id)
            ->where('last_active_at', '>=', $from)
            ->pluck('user_id');

        $rang = DB::table('pos_sales')
            ->where('store_id', $store->id)
            ->where('completed_at', '>=', $from)
            ->distinct()
            ->pluck('cashier_id');

        $ids = $seen->merge($rang)->map(fn ($id) => (int) $id)->unique();

        return self::staffAt($store)->filter(fn (User $user) => $ids->contains((int) $user->id))->values();
    }

    /** The owner's number, and those of staff who run stock takes at the branch. */
    public static function approverNumbers(Store $store): array
    {
        $vendor = $store->vendor;
        $managers = self::staffAt($store)
            ->filter(fn (User $user) => StockTakeAccess::canManage($user, (int) $vendor->id, (int) $store->id));

        return self::numbers($managers, self::ownerNumber($vendor));
    }

    /** The owner's WhatsApp from the notification settings, else their own phone. */
    public static function ownerNumber(Vendor $vendor): ?string
    {
        $settings = VendorNotificationSetting::forVendor($vendor);

        return $settings->hasOwnerNumber() ? $settings->owner_whatsapp : $vendor->user?->phone;
    }

    /** @return list<string>  usable numbers, each once, the extra first */
    private static function numbers(Collection $people, ?string $extra = null): array
    {
        return collect([$extra])
            ->merge($people->pluck('phone'))
            ->map(fn ($phone) => $phone ? PhoneNumber::toNigerianInternational(trim((string) $phone)) : null)
            ->filter(fn ($digits) => $digits !== null && preg_match('/^\d{10,15}$/', $digits))
            ->unique()
            ->values()
            ->all();
    }

    // ── Sending ──────────────────────────────────────────────────────────

    /**
     * Claim the day's slot for this reminder, then send. A second run the
     * same day (or one racing this) finds the slot taken and sends nothing.
     */
    private function once(?Store $store, string $type, string $subject, ?StockTake $stockTake, callable $send, ?Vendor $vendor = null): int
    {
        $vendorId = $store?->vendor_id ?? $vendor?->id;

        try {
            $id = DB::table('stock_take_reminders')->insertGetId([
                'vendor_id' => $vendorId,
                'store_id' => $store?->id,
                'stock_take_id' => $stockTake?->id,
                'type' => $type,
                'subject' => $subject,
                'sent_on' => BusinessDate::today(),
                'recipients' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return 0;
        }

        [$sent, $note] = $send();

        DB::table('stock_take_reminders')->where('id', $id)->update(['recipients' => $sent, 'note' => $note, 'updated_at' => now()]);

        return $sent;
    }

    /**
     * One WhatsApp per number, queued in the type's lane, until the shop's
     * daily ceiling is reached.
     *
     * @param  list<string>  $numbers
     * @return array{0: int, 1: string|null}  sent, and why some were not
     */
    private function send(Vendor $vendor, array $numbers, string $type, string $body, string $recipientType): array
    {
        if ($numbers === []) {
            return [0, 'No one with a phone number to send to.'];
        }

        $left = max(0, (int) ($vendor->stock_take_whatsapp_daily_limit ?? 20) - self::sentToday($vendor));
        $sent = 0;

        foreach (array_slice($numbers, 0, $left) as $number) {
            $message = DeliveryMessage::create([
                'vendor_id' => $vendor->id,
                'order_id' => null,
                'recipient_type' => $recipientType,
                'channel' => 'whatsapp',
                'to_number' => $number,
                'body' => $body,
                'status' => 'queued',
                'template_key' => self::KEYS[$type],
                'category' => DeliveryMessage::CATEGORY_TRANSACTIONAL,
            ]);

            $this->messaging->dispatch($message);
            $sent++;
        }

        $held = count($numbers) - $sent;

        return [$sent, $held > 0 ? "{$held} not sent: the shop's daily limit of Stock Take messages was reached." : null];
    }

    /** Stock Take WhatsApp messages this shop has sent today (Lagos). */
    public static function sentToday(Vendor $vendor): int
    {
        return DeliveryMessage::query()
            ->where('vendor_id', $vendor->id)
            ->whereIn('template_key', array_values(self::KEYS))
            ->where('created_at', '>=', BusinessDate::boundsFor(BusinessDate::today())[0])
            ->count();
    }
}
