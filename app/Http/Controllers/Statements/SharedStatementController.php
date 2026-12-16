<?php

declare(strict_types=1);

namespace App\Http\Controllers\Statements;

use App\Actions\Statements\SendStatementAction;
use App\Http\Controllers\Controller;
use App\Models\StatementLink;
use App\Services\Statements\MonthlyStatementPdf;
use App\Services\Statements\StatementDocument;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * A finalised statement opened from the link it was sent with. No login.
 *
 * The address is signed and expires with the link; the link must belong to
 * the branch in the address and to a statement of that branch; a revoked or
 * expired link opens nothing. An older version still opens, with a banner
 * saying a newer one exists.
 */
final class SharedStatementController extends Controller
{
    public function show(int $store, string $token): View|Response
    {
        $link = $this->link($store, $token);

        if (! $link->isLive()) {
            return response()->view('statements.shared-closed', ['link' => $link], 410);
        }

        $link->forceFill([
            'open_count' => $link->open_count + 1,
            'last_opened_at' => now(),
        ])->save();

        return view('statements.shared', [
            'link' => $link,
            'statement' => $link->statement,
            'pdfUrl' => SendStatementAction::url($link, 'statements.shared.pdf'),
        ]);
    }

    public function pdf(int $store, string $token, MonthlyStatementPdf $pdf): Response
    {
        $link = $this->link($store, $token);

        if (! $link->isLive()) {
            return response()->view('statements.shared-closed', ['link' => $link], 410);
        }

        $statement = $link->statement;

        return $pdf->make($statement->payload(), StatementDocument::forFinal($statement))
            ->stream($statement->reference.'.pdf');
    }

    private function link(int $store, string $token): StatementLink
    {
        $link = StatementLink::query()->with('statement.store')->where('token', $token)->first();

        abort_if(
            ! $link
            || (int) $link->store_id !== $store
            || (int) $link->statement?->store_id !== $store,
            404,
        );

        return $link;
    }
}
