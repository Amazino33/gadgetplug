<?php

declare(strict_types=1);

namespace App\Actions\Statements;

use App\Models\StatementLink;
use App\Models\User;
use App\Services\Statements\StatementAccess;
use RuntimeException;

/** Kill a statement link before it expires. The send stays in the log. */
final class RevokeStatementLinkAction
{
    public function execute(User $by, StatementLink $link): StatementLink
    {
        $link->loadMissing('statement.vendor');

        if (! StatementAccess::mayFinalise($by, $link->statement->vendor)) {
            throw new RuntimeException('Only the owner or GadgetPlug can revoke a statement link.');
        }

        if ($link->isRevoked()) {
            return $link;
        }

        $link->update(['revoked_at' => now(), 'revoked_by' => $by->id]);

        return $link->fresh();
    }
}
