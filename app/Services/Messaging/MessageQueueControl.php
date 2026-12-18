<?php

namespace App\Services\Messaging;

use App\Jobs\SendDeliveryMessageJob;
use App\Models\DeliveryMessage;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What the admin WhatsApp messages page needs from the queue: when each
 * waiting message will next be tried, and "send it now" / "don't send it".
 *
 * A queued message is a delivery_messages row plus a SendDeliveryMessageJob
 * row in the jobs table; the job's available_at is the real "next try" (the
 * throttle releases it with a delay, and a reminder outside its daytime hours
 * waits there until morning). A queued row with no job will never be sent.
 *
 * Send now and Cancel first take the pending job off the queue, with a delete
 * that only succeeds while no worker holds it, so a message can never be sent
 * by the worker and by hand at the same time.
 */
class MessageQueueControl
{
    /** Statuses "Send now" accepts. */
    public const SENDABLE = ['queued', DeliveryMessage::STATUS_HELD, 'failed'];

    /** Statuses "Cancel" accepts. */
    public const CANCELLABLE = ['queued', DeliveryMessage::STATUS_HELD];

    /** @var array<int, array{job_id: int, available_at: Carbon, reserved: bool}>|null */
    private ?array $jobs = null;

    /** Whether job rows can be read at all (the database queue driver). */
    public function canSeeQueue(): bool
    {
        return config('queue.default') === 'database';
    }

    /**
     * The pending job for each queued message, keyed by message id.
     *
     * @return array<int, array{job_id: int, available_at: Carbon, reserved: bool}>
     */
    public function pendingJobs(): array
    {
        if ($this->jobs !== null) {
            return $this->jobs;
        }

        $this->jobs = [];

        if (! $this->canSeeQueue()) {
            return $this->jobs;
        }

        $queues = array_values(array_unique([...SendDeliveryMessageJob::LANE_QUEUES, SendDeliveryMessageJob::QUEUE]));

        foreach ($this->jobsTable()->whereIn('queue', $queues)->orderBy('id')->get(['id', 'payload', 'available_at', 'reserved_at']) as $job) {
            $messageId = self::messageIdFromPayload((string) $job->payload);

            if ($messageId === null) {
                continue;
            }

            $this->jobs[$messageId] = [
                'job_id' => (int) $job->id,
                'available_at' => Carbon::createFromTimestamp((int) $job->available_at),
                'reserved' => $job->reserved_at !== null,
            ];
        }

        return $this->jobs;
    }

    /** @return array{job_id: int, available_at: Carbon, reserved: bool}|null */
    public function jobFor(DeliveryMessage $message): ?array
    {
        return $this->pendingJobs()[$message->id] ?? null;
    }

    public static function messageIdFromPayload(string $payload): ?int
    {
        $data = json_decode($payload, true);

        if (($data['displayName'] ?? null) !== SendDeliveryMessageJob::class) {
            return null;
        }

        return preg_match('/"deliveryMessageId";i:(\d+);/', (string) ($data['data']['command'] ?? ''), $m)
            ? (int) $m[1]
            : null;
    }

    /**
     * Send one message straight away, past the throttle's spacing and the
     * reminders' daytime hours. Not while WhatsApp is paused: that is the brake
     * for a broken or banned session, and a hand-pressed send would hit it too.
     *
     * @throws RuntimeException with a message for the admin when it cannot be sent now
     */
    public function sendNow(DeliveryMessage $message, ?User $by = null): DeliveryMessage
    {
        $message->refresh();

        if (! in_array($message->status, self::SENDABLE, true)) {
            throw new RuntimeException("This message is {$message->status}, so there is nothing to send.");
        }

        $messaging = app(MessagingService::class);
        $gate = app(WhatsAppGate::class);

        if ($message->channel === 'whatsapp' && $messaging->usesWawp() && $gate->isPaused()) {
            throw new RuntimeException('WhatsApp sending is paused. Check the Wawp session and press Resume on the WhatsApp page first.');
        }

        $this->takeOffQueue($message);

        $message->forceFill(['sent_by' => $by?->id])->save();

        $result = $messaging->send($message);

        if ($result->status === 'sent' && $result->channel === 'whatsapp') {
            $gate->noteSend($result);
        }

        return $result;
    }

    /** @throws RuntimeException when the message has already gone or is going right now */
    public function cancel(DeliveryMessage $message, ?User $by = null): DeliveryMessage
    {
        $message->refresh();

        if (! in_array($message->status, self::CANCELLABLE, true)) {
            throw new RuntimeException("This message is {$message->status}, so it cannot be cancelled.");
        }

        $this->takeOffQueue($message);

        $message->update([
            'status' => DeliveryMessage::STATUS_CANCELLED,
            'provider_response' => array_merge((array) $message->provider_response, [
                'cancelled_by' => $by?->id,
                'cancelled_at' => now()->toIso8601String(),
            ]),
        ]);

        return $message;
    }

    /** Delete the message's pending job, unless a worker has it right now. */
    private function takeOffQueue(DeliveryMessage $message): void
    {
        $job = $this->jobFor($message);

        if ($job === null) {
            return;
        }

        $deleted = $this->jobsTable()
            ->where('id', $job['job_id'])
            ->whereNull('reserved_at')
            ->delete();

        unset($this->jobs[$message->id]);

        if ($deleted === 0 && $this->jobsTable()->where('id', $job['job_id'])->exists()) {
            throw new RuntimeException('This message is being sent right now. Refresh in a minute to see how it went.');
        }
    }

    private function jobsTable()
    {
        $connection = config('queue.connections.database.connection');

        return DB::connection($connection)->table((string) config('queue.connections.database.table', 'jobs'));
    }
}
