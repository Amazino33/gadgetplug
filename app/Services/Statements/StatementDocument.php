<?php

declare(strict_types=1);

namespace App\Services\Statements;

use App\Models\FinalisedStatement;
use App\Support\Pos\BusinessDate;

/** The document details the PDF prints around a payload ($doc in the view). */
final class StatementDocument
{
    /** @return array<string, mixed> */
    public static function draft(): array
    {
        return ['status' => 'draft'];
    }

    /** @return array<string, mixed> */
    public static function forFinal(FinalisedStatement $statement): array
    {
        $statement->loadMissing('finaliser:id,name');

        return [
            'status' => 'final',
            'reference' => $statement->reference,
            'version' => $statement->version,
            'finalised_by' => $statement->finaliser?->name,
            'finalised_role' => $statement->finalised_role,
            'finalised_role_label' => $statement->roleLabel(),
            'finalised_at' => $statement->finalised_at->copy()->setTimezone(BusinessDate::timezone())->format('j M Y, g:ia'),
            'fingerprint' => $statement->fingerprint,
            'replaced' => $statement->isReplaced(),
        ];
    }
}
