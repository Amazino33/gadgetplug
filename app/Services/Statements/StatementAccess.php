<?php

declare(strict_types=1);

namespace App\Services\Statements;

use App\Models\FinalisedStatement;
use App\Models\User;
use App\Models\Vendor;

/**
 * Who may finalise, send and revoke a monthly statement: the vendor's owner,
 * and the platform super admin (GadgetPlug prepares and sends the statement
 * to the vendor). Managers with view_monthly_statement may view and download
 * it, nothing more.
 *
 * Confirming cash-book lines is not here and stays the owner's alone
 * (ResolveCashSubmissionAction): the admin did not receive that cash.
 */
final class StatementAccess
{
    public static function mayFinalise(User $user, Vendor $vendor): bool
    {
        return (int) $vendor->user_id === (int) $user->id || $user->isSuperAdmin();
    }

    /** The owner finalising their own statement is the owner, even if also an admin. */
    public static function roleOf(User $user, Vendor $vendor): string
    {
        return (int) $vendor->user_id === (int) $user->id
            ? FinalisedStatement::ROLE_OWNER
            : FinalisedStatement::ROLE_PLATFORM_ADMIN;
    }
}
