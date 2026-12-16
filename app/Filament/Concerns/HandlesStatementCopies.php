<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Actions\Statements\FinaliseStatementAction;
use App\Actions\Statements\RevokeStatementLinkAction;
use App\Actions\Statements\SendStatementAction;
use App\Models\FinalisedStatement;
use App\Models\StatementLink;
use App\Services\Statements\MonthlyStatementPdf;
use App\Services\Statements\Sending\StatementSender;
use App\Services\Statements\StatementAccess;
use App\Services\Statements\StatementDocument;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Download, finalise, send and revoke on a page that shows the monthly
 * statement: the vendor panel's Monthly Statement and the admin panel's
 * Monthly Statements. The page supplies store(), period(), statement() and
 * mayReach(); who may finalise is StatementAccess (the owner and the platform
 * super admin), checked again inside each action.
 */
trait HandlesStatementCopies
{
    public function mayFinalise(): bool
    {
        $user = auth()->user();
        $vendor = $this->store()?->vendor;

        return $user !== null && $vendor !== null && StatementAccess::mayFinalise($user, $vendor);
    }

    /** Finalised copies of the statement on screen, newest first. */
    public function finalised(): Collection
    {
        $store = $this->store();
        $period = $this->period();

        if (! $store || ! $period) {
            return new Collection;
        }

        return FinalisedStatement::query()
            ->where('store_id', $store->id)
            ->whereDate('period_from', $period->fromDate)
            ->whereDate('period_to', $period->toDate)
            ->with(['finaliser:id,name', 'links' => fn ($query) => $query->latest('sent_at')->latest('id'), 'links.sender:id,name', 'links.revoker:id,name'])
            ->orderByDesc('version')
            ->get();
    }

    /** Whether this page's user may reach a copy or link of this business and branch. */
    abstract protected function mayReach(int $vendorId, int $storeId): bool;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadDraft')
                ->label('Download PDF')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->visible(fn (): bool => $this->store() !== null && $this->period() !== null)
                ->action(function (): ?StreamedResponse {
                    $statement = $this->statement();

                    if (! $statement) {
                        return null;
                    }

                    return $this->pdfResponse($statement, StatementDocument::draft(), $this->fileName($statement, 'draft'));
                }),

            Action::make('finalise')
                ->label('Finalise')
                ->icon('heroicon-o-lock-closed')
                ->visible(fn (): bool => $this->mayFinalise() && $this->store() !== null && $this->period() !== null)
                ->disabled(fn (): bool => ! ($this->period()?->isComplete() ?? false))
                ->tooltip(fn (): ?string => ($this->period()?->isComplete() ?? false) ? null : 'This period has not ended yet.')
                ->requiresConfirmation()
                ->modalHeading('Finalise this statement?')
                ->modalDescription(fn (): HtmlString => $this->finaliseDescription())
                ->modalSubmitActionLabel('Finalise')
                ->action(function (): void {
                    $store = $this->store();
                    $period = $this->period();

                    if (! $store || ! $period) {
                        return;
                    }

                    try {
                        $copy = app(FinaliseStatementAction::class)->execute(auth()->user(), $store, $period);
                        Notification::make()
                            ->title('Finalised as '.$copy->reference)
                            ->body($copy->is_provisional ? 'Provisional: the watermark stays on this copy.' : null)
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
        ];
    }

    public function downloadFinalAction(): Action
    {
        return Action::make('downloadFinal')
            ->label('Download')
            ->icon('heroicon-o-arrow-down-tray')
            ->link()
            ->action(function (array $arguments): ?StreamedResponse {
                $copy = $this->finalisedCopy((int) ($arguments['id'] ?? 0));

                return $copy
                    ? $this->pdfResponse($copy->payload(), StatementDocument::forFinal($copy), $copy->reference.'.pdf')
                    : null;
            });
    }

    public function sendAction(): Action
    {
        return Action::make('send')
            ->label('Send by WhatsApp')
            ->icon('heroicon-o-paper-airplane')
            ->link()
            ->visible(fn (): bool => $this->mayFinalise())
            ->modalHeading('Send by WhatsApp')
            ->modalDescription('The message carries only the branch, the period and a link. The link works for 14 days and you can revoke it.')
            ->schema([
                TextInput::make('phone')
                    ->label('WhatsApp number')
                    ->tel()
                    ->required()
                    ->placeholder('080…'),
            ])
            ->modalSubmitActionLabel('Next')
            ->action(function (array $data, array $arguments): void {
                $copy = $this->finalisedCopy((int) ($arguments['id'] ?? 0));
                $phone = app(StatementSender::class)->normaliseRecipient((string) $data['phone']);

                if (! $copy || $phone === null) {
                    Notification::make()->title('That does not look like a WhatsApp number.')->danger()->send();

                    return;
                }

                // A second step showing the number exactly as it will be used.
                $this->replaceMountedAction('confirmSend', ['id' => $copy->id, 'phone' => $phone]);
            });
    }

    public function confirmSendAction(): Action
    {
        return Action::make('confirmSend')
            ->requiresConfirmation()
            ->icon('heroicon-o-paper-airplane')
            ->modalHeading(fn (array $arguments): string => 'Send to +'.($arguments['phone'] ?? '').'?')
            ->modalDescription(function (array $arguments): string {
                $copy = $this->finalisedCopy((int) ($arguments['id'] ?? 0));

                return $copy
                    ? "The {$copy->period_label} statement for {$copy->store?->name} (version {$copy->version}). Check the number: whoever has it can open the statement for 14 days."
                    : '';
            })
            ->modalSubmitActionLabel('Send')
            ->action(function (array $arguments): void {
                $copy = $this->finalisedCopy((int) ($arguments['id'] ?? 0));

                if (! $copy) {
                    return;
                }

                try {
                    $link = app(SendStatementAction::class)->execute(auth()->user(), $copy, (string) ($arguments['phone'] ?? ''), app(StatementSender::class));

                    $link->send_status === 'failed'
                        ? Notification::make()->title('Not sent')->body('WhatsApp did not take it. The attempt is in the log; try again later.')->danger()->send()
                        : Notification::make()->title('Sent to +'.$link->recipient)->success()->send();
                } catch (Throwable $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                }
            });
    }

    public function revokeLinkAction(): Action
    {
        return Action::make('revokeLink')
            ->label('Revoke link')
            ->color('danger')
            ->link()
            ->visible(fn (): bool => $this->mayFinalise())
            ->requiresConfirmation()
            ->modalHeading('Revoke this link?')
            ->modalDescription('It stops working at once. The send stays in the log.')
            ->modalSubmitActionLabel('Revoke')
            ->action(function (array $arguments): void {
                $link = StatementLink::query()->find((int) ($arguments['id'] ?? 0));

                if (! $link || ! $this->mayReach((int) $link->vendor_id, (int) $link->store_id)) {
                    return;
                }

                try {
                    app(RevokeStatementLinkAction::class)->execute(auth()->user(), $link);
                    Notification::make()->title('Link revoked')->success()->send();
                } catch (Throwable $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                }
            });
    }

    private function finalisedCopy(int $id): ?FinalisedStatement
    {
        $copy = FinalisedStatement::query()->with('store')->find($id);

        return $copy && $this->mayReach((int) $copy->vendor_id, (int) $copy->store_id) ? $copy : null;
    }

    private function finaliseDescription(): HtmlString
    {
        $statement = $this->statement();
        $reasons = $statement['provisional']['reasons'] ?? [];
        $next = $this->finalised()->max('version');

        $html = '<p>This freezes the statement exactly as it stands now'
            .($next ? ' as version '.($next + 1).'. Version '.$next.' is kept and marked replaced.' : '.')
            .' A frozen copy never changes.</p>';

        if ($reasons !== []) {
            $html .= '<p class="mt-3 font-semibold text-danger-600">It is still provisional. The PROVISIONAL watermark stays on this copy:</p><ul class="mt-1 list-disc ps-5 text-start">';

            foreach ($reasons as $reason) {
                $html .= '<li>'.e($reason['label']).'</li>';
            }

            $html .= '</ul>';
        }

        return new HtmlString($html);
    }

    /** @param  array<string, mixed>  $statement  @param  array<string, mixed>  $doc */
    private function pdfResponse(array $statement, array $doc, string $fileName): StreamedResponse
    {
        $output = app(MonthlyStatementPdf::class)->make($statement, $doc)->output();

        return response()->streamDownload(fn () => print ($output), $fileName, ['Content-Type' => 'application/pdf']);
    }

    /** @param  array<string, mixed>  $statement */
    private function fileName(array $statement, string $suffix): string
    {
        $store = preg_replace('/[^A-Za-z0-9]+/', '-', (string) $statement['meta']['store']['name']);

        return 'Statement-'.trim((string) $store, '-').'-'.$statement['meta']['period']['from_date'].'-'.$suffix.'.pdf';
    }
}
