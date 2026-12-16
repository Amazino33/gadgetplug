<?php

declare(strict_types=1);

namespace App\Actions\Statements;

use App\Models\FinalisedStatement;
use App\Models\StatementLink;
use App\Models\User;
use App\Services\Statements\Sending\StatementSender;
use App\Services\Statements\StatementAccess;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Send a finalised statement's link to one recipient.
 *
 * The link is signed, opens only this statement at this branch, and expires
 * after 14 days or when revoked. The send is logged before it is attempted,
 * so a send that fails is on the record too.
 */
final class SendStatementAction
{
    public function execute(User $by, FinalisedStatement $statement, string $recipient, StatementSender $sender): StatementLink
    {
        $statement->loadMissing('vendor', 'store');

        if (! StatementAccess::mayFinalise($by, $statement->vendor)) {
            throw new RuntimeException('Only the owner or GadgetPlug can send a statement.');
        }

        if ($statement->isReplaced()) {
            throw new RuntimeException('A newer version of this statement exists. Send that one.');
        }

        $to = $sender->normaliseRecipient($recipient);

        if ($to === null) {
            throw new RuntimeException('That does not look like a number this can be sent to.');
        }

        $link = StatementLink::create([
            'monthly_statement_id' => $statement->id,
            'vendor_id' => $statement->vendor_id,
            'store_id' => $statement->store_id,
            'token' => Str::random(40),
            'channel' => $sender->channel(),
            'recipient' => $to,
            'sent_by' => $by->id,
            'sent_at' => now(),
            'expires_at' => now()->addDays(StatementLink::EXPIRES_DAYS),
            'send_status' => 'queued',
        ]);

        $result = $sender->send($link, self::url($link));

        $link->update([
            'send_status' => $result->status,
            'delivery_message_id' => $result->deliveryMessageId,
        ]);

        return $link->fresh();
    }

    /** The signed address, bound to the branch and the link, good until the link expires. */
    public static function url(StatementLink $link, string $route = 'statements.shared'): string
    {
        return URL::temporarySignedRoute($route, $link->expires_at, [
            'store' => $link->store_id,
            'token' => $link->token,
        ]);
    }
}
