<?php

namespace App\Filament\Vendor\Resources\CashSubmissions\Pages;

use App\Actions\Cash\CashBackfillWindowAction;
use App\Actions\Cash\LogTillExpenseAction;
use App\Actions\Cash\RecordPastHandoverAction;
use App\Actions\Cash\ResolveCashSubmissionAction;
use App\Actions\Cash\SubmitCashAction;
use App\Filament\Vendor\Resources\CashSubmissions\CashSubmissionResource;
use App\Models\CashBackfillWindow;
use App\Models\CashSubmission;
use App\Models\Store;
use App\Models\User;
use App\Services\ActiveStore;
use App\Services\Auth\StorePermission;
use App\Services\Cash\CashBackfillRules;
use App\Services\Cash\CashDrawer;
use App\Services\Cash\CashHandoffToken;
use App\Services\QrCode;
use App\Support\Pos\BusinessDate;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Throwable;

class ListCashSubmissions extends ListRecords
{
    protected static string $resource = CashSubmissionResource::class;

    public function getSubheading(): ?HtmlString
    {
        $vendor = filament()->getTenant();
        $storeId = ActiveStore::currentId() ?? $vendor->defaultStore?->id;

        if (! $storeId) {
            return null;
        }

        $holding = CashDrawer::expectedFrom($vendor->id, $storeId, auth()->id());

        $line = $holding > 0
            ? 'You are holding <strong>₦'.number_format($holding, 2).'</strong> in takings that have not been handed over.'
            : 'You are not holding any takings.';

        // Which days the paper cash book can still be copied in for.
        if (($this->mayRecordPast() || $this->isOwner()) && ($store = $this->currentStore())) {
            $line .= '<br><span class="text-xs">'.e(CashBackfillRules::describe($store)).'</span>';
        }

        return new HtmlString($line);
    }

    protected function getHeaderActions(): array
    {
        return [
            // ── The paper cash book (Phase 3) ────────────────────────────────
            // Copied in blind: the form shows no expected figure, and the
            // statement compares the days afterwards. Every line waits for the
            // owner to confirm it.
            Action::make('recordPast')
                ->label('Copy from the cash book')
                ->icon('heroicon-o-book-open')
                ->color('gray')
                ->visible(fn () => $this->mayRecordPast())
                ->modalHeading('Copy a handover from the cash book')
                ->modalDescription('Write it exactly as the book has it. The owner confirms each one.')
                ->schema([
                    DatePicker::make('date')
                        ->label('Day in the book')
                        ->required()
                        ->native(false)
                        ->displayFormat('D j M Y')
                        ->maxDate(fn () => BusinessDate::today())
                        ->helperText(fn () => ($store = $this->currentStore()) ? CashBackfillRules::describe($store) : null),

                    Select::make('handed_by')
                        ->label('Handed over by')
                        ->options(fn () => $this->possibleSubmitters())
                        ->default(fn () => array_key_exists(auth()->id(), $this->possibleSubmitters()) ? auth()->id() : null)
                        ->required()
                        ->searchable(),

                    TextInput::make('amount')
                        ->label('Amount handed over')
                        ->numeric()
                        ->required()
                        ->minValue(0.01)
                        ->prefix('₦'),

                    Select::make('handed_to')
                        ->label('Handed to')
                        ->options(fn () => $this->possibleBookReceivers())
                        ->searchable()
                        ->helperText('Or type their name below if they have no account here.'),

                    TextInput::make('handed_to_name')
                        ->label('Handed to (name as written in the book)')
                        ->maxLength(120)
                        ->requiredWithout('handed_to'),

                    Textarea::make('note')
                        ->label('Book page or anything written beside it')
                        ->rows(2),
                ])
                ->action(function (array $data) {
                    $store = $this->currentStore();

                    try {
                        $submission = app(RecordPastHandoverAction::class)->execute(
                            recorder: auth()->user(),
                            store: $store,
                            handedBy: User::findOrFail($data['handed_by']),
                            date: CarbonImmutable::parse($data['date'])->format('Y-m-d'),
                            amount: (float) $data['amount'],
                            handedTo: filled($data['handed_to'] ?? null) ? User::findOrFail($data['handed_to']) : null,
                            handedToName: $data['handed_to_name'] ?? null,
                            note: $data['note'] ?? null,
                        );
                    } catch (Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()
                        ->title($submission->reference.' copied in')
                        ->body('Waiting for the owner to confirm it.')
                        ->success()
                        ->send();
                }),

            Action::make('bookForm')
                ->label('Print blank book form')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->visible(fn () => $this->mayRecordPast())
                ->modalHeading('Blank form for copying the cash book')
                ->modalDescription('One line per day, nothing filled in from the system. Staff copy the book onto it, then type it in.')
                ->schema([
                    Select::make('month')
                        ->label('Month')
                        ->options(fn () => $this->monthOptions())
                        ->default(fn () => array_keys($this->monthOptions())[1] ?? null)
                        ->required(),
                ])
                ->action(fn (array $data) => $this->redirect(
                    route('cash.book-form', ['store' => $this->currentStore()->id, 'month' => $data['month']]),
                )),

            Action::make('openDays')
                ->label('Open days for the cash book')
                ->icon('heroicon-o-lock-open')
                ->color('gray')
                ->visible(fn () => $this->isOwner())
                ->modalHeading('Let staff copy the book in for days already recorded live')
                ->modalDescription('Only needed when the book has a handover the system missed. Every line still waits for you to confirm it.')
                ->schema([
                    DatePicker::make('from_date')->label('From')->required()->native(false)->maxDate(fn () => BusinessDate::today()),
                    DatePicker::make('to_date')->label('To')->required()->native(false)->maxDate(fn () => BusinessDate::today()),
                    Select::make('open_for')
                        ->label('Keep open for')
                        ->options([1 => '1 day', 3 => '3 days', 7 => '7 days', 14 => '14 days', 30 => '30 days'])
                        ->default(7)
                        ->required(),
                    Textarea::make('note')->label('Why')->rows(2),
                ])
                ->action(function (array $data) {
                    try {
                        app(CashBackfillWindowAction::class)->open(
                            owner: auth()->user(),
                            store: $this->currentStore(),
                            fromDate: CarbonImmutable::parse($data['from_date'])->format('Y-m-d'),
                            toDate: CarbonImmutable::parse($data['to_date'])->format('Y-m-d'),
                            openForDays: (int) $data['open_for'],
                            note: $data['note'] ?? null,
                        );
                    } catch (Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()->title('Days opened for the cash book')->success()->send();
                }),

            Action::make('closeDays')
                ->label('Close days')
                ->icon('heroicon-o-lock-closed')
                ->color('gray')
                ->visible(fn () => $this->isOwner() && ($store = $this->currentStore()) && CashBackfillRules::openWindows($store)->isNotEmpty())
                ->schema([
                    Select::make('window')
                        ->label('Which')
                        ->options(fn () => CashBackfillRules::openWindows($this->currentStore())
                            ->mapWithKeys(fn (CashBackfillWindow $w) => [$w->id => $w->from_date->format('j M').' – '.$w->to_date->format('j M Y')])
                            ->all())
                        ->required(),
                ])
                ->action(function (array $data) {
                    $window = CashBackfillWindow::where('store_id', $this->currentStore()->id)->findOrFail($data['window']);

                    try {
                        app(CashBackfillWindowAction::class)->close(auth()->user(), $window);
                    } catch (Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()->title('Closed')->success()->send();
                }),

            // Sits beside submitting rather than in an accounts screen, because
            // it has to be done at the moment the money leaves the till by the
            // person who spent it. An expense declared later, once a shortage
            // has already been put to somebody, is indistinguishable from an
            // excuse.
            Action::make('logExpense')
                ->label('Log till spending')
                ->icon('heroicon-o-banknotes')
                ->color('gray')
                ->visible(fn () => $this->canSubmit())
                ->modalHeading('Money spent out of the till')
                ->modalDescription('Declare it now and it comes off what you are expected to hand over. Undeclared, it shows up as a shortage.')
                ->schema([
                    TextInput::make('amount')
                        ->label('Amount spent')
                        ->numeric()
                        ->required()
                        ->minValue(0.01)
                        ->prefix('₦'),

                    Textarea::make('reason')
                        ->label('What it went on')
                        ->required()
                        ->rows(2)
                        ->placeholder('e.g. Diesel for the generator, data for the POS terminal'),
                ])
                ->action(function (array $data) {
                    $vendor = filament()->getTenant();

                    try {
                        app(LogTillExpenseAction::class)->execute(
                            loggedBy: auth()->user(),
                            store: ActiveStore::currentId() ?? $vendor->defaultStore->id,
                            amount: (float) $data['amount'],
                            reason: $data['reason'],
                        );
                    } catch (Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()
                        ->title('Spending recorded')
                        ->body('₦'.number_format((float) $data['amount'], 2).' comes off what you owe.')
                        ->success()
                        ->send();
                }),

            Action::make('submit')
                ->label('Submit cash')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('primary')
                ->visible(fn () => $this->canSubmit())
                ->schema([
                    Select::make('received_by')
                        ->label('Handing it to')
                        ->options(fn () => $this->possibleReceivers())
                        // Optional now. Naming somebody in advance means only
                        // they can answer for it; leaving it blank produces a
                        // code for whoever actually turns up to take the money,
                        // which is how it usually happens.
                        ->placeholder('Whoever scans the code')
                        ->helperText('Leave blank to hand it to whoever comes for it. They scan your code to confirm.')
                        ->searchable(),

                    TextInput::make('amount')
                        ->label('Amount handed over')
                        ->numeric()
                        ->required()
                        ->prefix('₦')
                        ->default(fn () => $this->expectedNow())
                        ->helperText(fn () => 'The system expects ₦'.number_format($this->expectedNow(), 2).'.'),

                    Textarea::make('reason')
                        ->label('Why the difference?')
                        ->rows(2)
                        // Asked for only when it is needed, and required then:
                        // a difference has to be explained by the person who
                        // knows what happened, while they are still standing
                        // there.
                        ->visible(fn (Get $get) => abs((float) $get('amount') - $this->expectedNow()) >= 0.01)
                        ->required(fn (Get $get) => abs((float) $get('amount') - $this->expectedNow()) >= 0.01),
                ])
                ->action(function (array $data) {
                    $vendor = filament()->getTenant();

                    try {
                        $submission = app(SubmitCashAction::class)->execute(
                            submitter: auth()->user(),
                            receiver: filled($data['received_by'] ?? null)
                                ? User::findOrFail($data['received_by'])
                                : null,
                            store: ActiveStore::currentId() ?? $vendor->defaultStore->id,
                            amount: (float) $data['amount'],
                            reason: $data['reason'] ?? null,
                        );
                    } catch (Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()
                        ->title($submission->reference.' recorded')
                        ->body($submission->receiver
                            ? 'Waiting for '.$submission->receiver->name.' to confirm they got it.'
                            : 'Show your code to whoever takes the money, so they can confirm it.')
                        ->success()
                        ->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('handed_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('reference')
                    ->label('Ref')
                    ->fontFamily('mono')
                    ->searchable(),

                Tables\Columns\TextColumn::make('submitter.name')
                    ->label('From')
                    ->searchable(),

                Tables\Columns\TextColumn::make('to')
                    ->label('To')
                    ->state(fn (CashSubmission $record) => $record->receiverName()),

                Tables\Columns\TextColumn::make('amount')
                    ->label('Handed over')
                    ->money('NGN')
                    ->sortable(),

                Tables\Columns\TextColumn::make('expected_amount')
                    ->label('Expected')
                    ->money('NGN')
                    // None on a line copied from the cash book: it was copied blind.
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('variance')
                    ->label('Difference')
                    ->state(fn (CashSubmission $record) => $record->variance())
                    ->money('NGN')
                    ->placeholder('—')
                    ->color(fn ($state) => abs((float) $state) < 0.01 ? 'gray' : ((float) $state < 0 ? 'danger' : 'warning'))
                    ->weight('bold')
                    ->description(fn (CashSubmission $record) => $record->reason),

                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        CashSubmission::STATUS_CONFIRMED => 'success',
                        CashSubmission::STATUS_DISPUTED => 'danger',
                        default => 'warning',
                    })
                    ->description(fn (CashSubmission $record) => $record->dispute_note),

                // When the cash changed hands. A line from the cash book has the
                // book's day only, and says when and by whom it was typed in.
                Tables\Columns\TextColumn::make('handed_at')
                    ->label('When')
                    ->formatStateUsing(fn ($state, CashSubmission $record) => $record->isBackfill()
                        ? $record->handed_at->copy()->setTimezone(BusinessDate::timezone())->format('d M Y')
                        : $record->handed_at->copy()->setTimezone(BusinessDate::timezone())->format('d M Y, g:ia'))
                    ->description(fn (CashSubmission $record) => $record->isBackfill()
                        ? 'From the cash book · typed in '.$record->created_at->copy()->setTimezone(BusinessDate::timezone())->format('d M')
                            .($record->recorder ? ' by '.$record->recorder->name : '')
                        : null)
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        CashSubmission::STATUS_PENDING => 'Waiting to be confirmed',
                        CashSubmission::STATUS_CONFIRMED => 'Confirmed',
                        CashSubmission::STATUS_DISPUTED => 'Disputed',
                    ]),

                Tables\Filters\SelectFilter::make('source')
                    ->label('Where from')
                    ->options([
                        CashSubmission::SOURCE_LIVE => 'Recorded at the handover',
                        CashSubmission::SOURCE_BACKFILL => 'Copied from the cash book',
                    ]),

                Tables\Filters\Filter::make('short')
                    ->label('Short only')
                    ->query(fn ($query) => $query->whereColumn('amount', '<', 'expected_amount')),
            ])
            ->recordActions([
                Action::make('showCode')
                    ->label('Show code')
                    ->icon('heroicon-o-qr-code')
                    ->color('primary')
                    // Only the person who handed it over, and only while it is
                    // still unanswered. A code for a settled handover would
                    // open nothing.
                    ->visible(fn (CashSubmission $record) => $record->isPending()
                        && ! $record->isBackfill()
                        && (int) $record->submitted_by === auth()->id())
                    ->modalHeading(fn (CashSubmission $record) => 'Handing over ₦'.number_format((float) $record->amount, 2))
                    ->modalDescription('Let the person taking the money scan this. It expires in '
                        .CashHandoffToken::TTL_MINUTES.' minutes and works once.')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Done')
                    ->modalContent(function (CashSubmission $record) {
                        // A fresh code each time it is opened. They are
                        // single-use and short-lived, and the handover itself
                        // can only be answered once whichever code is used.
                        $url = route('cash.handoff', CashHandoffToken::issue($record));

                        return new HtmlString(
                            '<div class="flex flex-col items-center gap-3 py-4">'
                            .QrCode::svg($url, 240)
                            .'<p class="text-sm text-gray-500">'.$record->reference.'</p>'
                            .'</div>'
                        );
                    }),

                Action::make('confirm')
                    ->label(fn (CashSubmission $record) => $record->isBackfill() ? 'Confirm' : 'I got this')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalDescription(fn (CashSubmission $record) => $record->isBackfill()
                        ? 'Confirm that, as the cash book says, '.$record->submitter->name.' handed ₦'
                            .number_format((float) $record->amount, 2).' to '.($record->receiverName() ?? 'somebody').' on '
                            .$record->handed_at->copy()->setTimezone(BusinessDate::timezone())->format('j M Y').'.'
                        : 'Confirm that '.$record->submitter->name
                            .' handed you ₦'.number_format((float) $record->amount, 2).'.')
                    // Only the person named as receiving, which is the control.
                    ->visible(fn (CashSubmission $record) => $record->isPending()
                        && $this->mayAnswerFor($record))
                    // A cash-book line: the owner may add a note. It goes on the
                    // monthly statement next to the line.
                    ->schema(fn (CashSubmission $record) => $record->isBackfill() ? [
                        Textarea::make('note')
                            ->label('Note (optional)')
                            ->helperText('Shown on the monthly statement next to this line.')
                            ->rows(2)
                            ->maxLength(500),
                    ] : [])
                    ->action(function (CashSubmission $record, array $data) {
                        try {
                            app(ResolveCashSubmissionAction::class)->confirm($record, auth()->user(), $data['note'] ?? null);
                            Notification::make()->title('Confirmed')->success()->send();
                        } catch (Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),

                // The conversation the statement flagged, finally recordable.
                // Without this a contested handover sat as 'disputed' forever
                // and the money stayed on the submitter with no way to close it.
                Action::make('settle')
                    ->label('Settle it')
                    ->icon('heroicon-o-scale')
                    ->color('warning')
                    ->visible(fn (CashSubmission $record) => $record->isDisputed()
                        && $this->maySettle($record))
                    ->modalHeading(fn (CashSubmission $record) => 'Settle '.$record->reference)
                    ->modalDescription(fn (CashSubmission $record) => sprintf(
                        '%s says they handed over ₦%s. %s recorded ₦%s. The difference is ₦%s.',
                        $record->submitter->name,
                        number_format((float) $record->amount, 2),
                        $record->receiver?->name ?? 'The receiver',
                        number_format((float) ($record->disputed_amount ?? 0), 2),
                        number_format($record->disputedGap(), 2),
                    ))
                    ->schema([
                        Radio::make('outcome')
                            ->label('What was agreed?')
                            ->options([
                                CashSubmission::OUTCOME_ACCEPTED => 'The full amount did arrive — accept the claim',
                                CashSubmission::OUTCOME_CHARGED => 'The difference is down to the submitter — charge them',
                                CashSubmission::OUTCOME_WRITTEN_OFF => 'Write the difference off — nobody pays it',
                            ])
                            ->required(),

                        Textarea::make('note')
                            ->label('What was agreed, in words')
                            ->rows(2)
                            ->required()
                            ->placeholder('e.g. Recounted together, two notes had stuck together'),
                    ])
                    ->action(function (CashSubmission $record, array $data) {
                        try {
                            app(ResolveCashSubmissionAction::class)->settle(
                                $record, auth()->user(), $data['outcome'], $data['note'],
                            );
                        } catch (Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()
                            ->title('Settled')
                            ->body(match ($data['outcome']) {
                                CashSubmission::OUTCOME_CHARGED => 'The difference now sits on '.$record->submitter->name.'.',
                                CashSubmission::OUTCOME_ACCEPTED => 'The full amount is credited to '.$record->submitter->name.'.',
                                default => 'The difference has been written off.',
                            })
                            ->success()
                            ->send();
                    }),

                Action::make('dispute')
                    ->label(fn (CashSubmission $record) => $record->isBackfill() ? 'Dispute' : 'Not what I got')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->color('danger')
                    ->visible(fn (CashSubmission $record) => $record->isPending()
                        && $this->mayAnswerFor($record))
                    ->schema([
                        TextInput::make('disputed_amount')
                            ->label(fn (CashSubmission $record) => $record->isBackfill() ? 'What actually arrived, if you know' : 'What actually reached you')
                            ->numeric()
                            ->prefix('₦'),
                        Textarea::make('note')
                            ->label('What happened')
                            ->required()
                            ->rows(2),
                    ])
                    ->action(function (CashSubmission $record, array $data) {
                        try {
                            app(ResolveCashSubmissionAction::class)->dispute(
                                $record,
                                auth()->user(),
                                $data['note'],
                                $data['disputed_amount'] !== null ? (float) $data['disputed_amount'] : null,
                            );
                            Notification::make()
                                ->title('Disputed')
                                ->body('The money stays on '.$record->submitter->name.' until it is sorted.')
                                ->warning()
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
            ])
            ->emptyStateHeading('No cash handed over yet')
            ->emptyStateDescription('When a storekeeper submits their takings, it appears here for the person receiving it to confirm.');
    }

    private function expectedNow(): float
    {
        $vendor = filament()->getTenant();

        return CashDrawer::expectedFrom(
            $vendor->id,
            ActiveStore::currentId() ?? $vendor->defaultStore?->id ?? 0,
            auth()->id(),
        );
    }

    /**
     * Whether the signed-in person may answer for this handover.
     *
     * Named in advance means only them. Otherwise it is whoever can receive
     * cash at that particular branch — and never the person who handed it over,
     * whatever else they hold.
     */
    private function mayAnswerFor(CashSubmission $record): bool
    {
        if ((int) $record->submitted_by === auth()->id()) {
            return false;
        }

        // Copied from the cash book: only the owner answers for it.
        if ($record->isBackfill()) {
            return $this->isOwner();
        }

        if ($record->received_by !== null) {
            return (int) $record->received_by === auth()->id();
        }

        return StorePermission::allows(
            auth()->user(),
            (int) $record->vendor_id,
            (int) $record->store_id,
            'receive_cash',
        );
    }

    /**
     * Whether the signed-in person may settle this disagreement.
     *
     * Not either party to it, unless they own the business — in a small shop
     * the owner is often one of the two, and an unsettleable dispute is worse
     * than one decided by the person whose money it is.
     */
    private function maySettle(CashSubmission $record): bool
    {
        $vendor = filament()->getTenant();
        $user = auth()->user();

        if ($record->isBackfill()) {
            return $this->isOwner();
        }

        if ($user->isSuperAdmin() || $vendor?->isOwner($user)) {
            return true;
        }

        if (in_array(auth()->id(), [(int) $record->submitted_by, (int) $record->received_by], true)) {
            return false;
        }

        return StorePermission::allows($user, (int) $record->vendor_id, (int) $record->store_id, 'receive_cash');
    }

    private function canSubmit(): bool
    {
        $vendor = filament()->getTenant();

        return $vendor && auth()->user()->hasVendorPermission($vendor->id, 'submit_cash');
    }

    /**
     * Who cash may be handed to: anyone on the team who can receive it, minus
     * yourself. Handing to yourself would leave one name on a two-name record.
     */
    private function possibleReceivers(): array
    {
        $vendor = filament()->getTenant();

        return $vendor->users()
            ->get()
            ->push($vendor->user)
            ->filter()
            ->unique('id')
            ->reject(fn (User $user) => $user->id === auth()->id())
            ->filter(fn (User $user) => $user->hasVendorPermission($vendor->id, 'receive_cash'))
            ->pluck('name', 'id')
            ->all();
    }

    private function currentStore(): ?Store
    {
        $vendor = filament()->getTenant();
        $storeId = ActiveStore::currentId() ?? $vendor?->defaultStore?->id;

        return $storeId ? Store::where('vendor_id', $vendor->id)->find($storeId) : null;
    }

    private function isOwner(): bool
    {
        $vendor = filament()->getTenant();

        return $vendor !== null && $vendor->isOwner(auth()->user());
    }

    /** May copy handovers in from the cash book at the branch being worked in. */
    private function mayRecordPast(): bool
    {
        $store = $this->currentStore();

        return $store !== null
            && StorePermission::allows(auth()->user(), (int) $store->vendor_id, (int) $store->id, 'record_past_handovers');
    }

    /** @return array<int, string> */
    private function possibleSubmitters(): array
    {
        $store = $this->currentStore();

        return $store ? CashBackfillRules::possibleSubmitters($store)->pluck('name', 'id')->all() : [];
    }

    /**
     * Who the book can say took the cash: anyone who may receive cash, and the
     * owner. Unlike a live handover, the person typing it in may be one of them.
     *
     * @return array<int, string>
     */
    private function possibleBookReceivers(): array
    {
        $vendor = filament()->getTenant();

        return $vendor->users()
            ->get()
            ->push($vendor->user)
            ->filter()
            ->unique('id')
            ->filter(fn (User $user) => $vendor->isOwner($user) || $user->hasVendorPermission($vendor->id, 'receive_cash'))
            ->pluck('name', 'id')
            ->all();
    }

    /** This month and the 11 before it, newest first, as YYYY-MM => "November 2026". */
    private function monthOptions(): array
    {
        $first = CarbonImmutable::parse(BusinessDate::today())->startOfMonth();
        $options = [];

        for ($i = 0; $i < 12; $i++) {
            $month = $first->subMonthsNoOverflow($i);
            $options[$month->format('Y-m')] = $month->format('F Y');
        }

        return $options;
    }
}
