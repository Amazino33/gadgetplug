<?php

declare(strict_types=1);

namespace App\Services\Statements\Sending;

use App\Models\DeliveryMessage;
use App\Models\StatementLink;
use App\Services\Messaging\MessagingService;
use App\Services\Messaging\PhoneNumber;

/**
 * The statement link by WhatsApp, through the platform's messaging service
 * (its driver, throttle, pause and test redirect all apply). The message row
 * is kept in delivery_messages like every other WhatsApp the platform sends.
 */
final class WhatsAppStatementSender implements StatementSender
{
    public function __construct(private readonly MessagingService $messaging) {}

    public function channel(): string
    {
        return 'whatsapp';
    }

    public function normaliseRecipient(string $recipient): ?string
    {
        $digits = PhoneNumber::toNigerianInternational(trim($recipient));

        return $digits !== null && preg_match('/^\d{10,15}$/', $digits) ? $digits : null;
    }

    public function send(StatementLink $link, string $url): StatementSendResult
    {
        $statement = $link->statement;

        $message = DeliveryMessage::create([
            'vendor_id' => $link->vendor_id,
            'order_id' => null,
            'recipient_type' => 'statement',
            'channel' => 'whatsapp',
            'to_number' => $link->recipient,
            'body' => self::body($statement->store?->name ?? 'your branch', $statement->period_label, $url),
            'status' => 'queued',
            'template_key' => 'monthly_statement_link',
            'category' => DeliveryMessage::CATEGORY_TRANSACTIONAL,
            'sent_by' => $link->sent_by,
        ]);

        // Sent now, not queued: the person pressing Send is watching.
        $message = $this->messaging->send($message);

        return new StatementSendResult(
            status: (string) $message->status,
            deliveryMessageId: (int) $message->id,
            error: $message->status === 'failed' ? (string) (($message->provider_response['error'] ?? null) ?: 'not sent') : null,
        );
    }

    /** No figures: the branch, the period and the link, nothing else. */
    public static function body(string $store, string $period, string $url): string
    {
        return "*Monthly statement — {$store}*\n{$period}\n\nOpen it here:\n{$url}";
    }
}
