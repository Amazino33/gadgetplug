<?php

declare(strict_types=1);

namespace App\Services\Statements\Sending;

use App\Models\StatementLink;

/**
 * Hands a finalised statement's link to somebody, by one channel.
 *
 * WhatsApp is the only one today; email can be added as another
 * implementation without touching the send log or the link. The message
 * carries no figures: only the branch, the period and the link.
 */
interface StatementSender
{
    /** The channel's name as it goes in the send log: whatsapp, email, … */
    public function channel(): string;

    /** Whether $recipient is something this channel can deliver to, normalised; null if not. */
    public function normaliseRecipient(string $recipient): ?string;

    public function send(StatementLink $link, string $url): StatementSendResult;
}
