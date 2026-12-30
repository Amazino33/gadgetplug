<?php

namespace App\Filament\Vendor\Resources\CustomerDebts\Widgets;

use App\Actions\Pos\AssignDebtToCustomerAction;
use App\Filament\Vendor\Resources\CustomerDebts\CustomerDebtResource;
use App\Filament\Vendor\Resources\Customers\CustomerResource;
use App\Models\DebtToReview;
use App\Models\PosCustomer;
use App\Services\Customers\SaleCustomer;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Credit sales nobody is named for, at the top of Customer Debts until somebody
 * is. Not there at all when there are none, which is nearly always.
 */
class DebtsNeedingReview extends TableWidget
{
    /** Up to this many, the whole list goes with the box and is searched on the page. */
    private const LISTED = 1000;

    /** A number typed any usual way, turned into the 0803... it is saved as. */
    private const TIDY_NUMBER = <<<'JS'
        if (/^\+?\d[\d\s()-]*$/.test($event.target.value)) {
            const saved = $event.target.value.replace(/[\s()-]/g, '').replace(/^(\+234|234(?=[789]))/, '0').replace(/^00+/, '0')
            if (saved !== $event.target.value) $event.target.value = saved
        }
        JS;

    protected static bool $isDiscovered = false;

    protected string $view = 'filament.vendor.widgets.debts-needing-review';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return CustomerDebtResource::needsReview()->exists();
    }

    protected function getViewData(): array
    {
        return ['label' => CustomerDebtResource::needsReviewLabel()];
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Needs review')
            ->query(fn () => CustomerDebtResource::needsReview()->with(['sale.cashier', 'store']))
            ->defaultSort('created_at')
            ->paginated([10, 25])
            ->columns([
                TextColumn::make('sale.reference')
                    ->label('Sale')
                    ->weight('bold')
                    ->description(fn (DebtToReview $record) => $record->sale->completed_at?->timezone('Africa/Lagos')->format('D j M Y, g:ia')),
                TextColumn::make('owed')
                    ->label('Owed')
                    ->state(fn (DebtToReview $record) => $record->owed())
                    ->money('NGN')
                    ->color('danger')
                    ->weight('bold'),
                TextColumn::make('sale.cashier.name')
                    ->label('Sold by')
                    ->placeholder('Not known')
                    ->description(fn (DebtToReview $record) => $record->store?->name),
                TextColumn::make('sent')
                    ->label('Written at the till')
                    ->state(fn (DebtToReview $record) => self::sent($record))
                    ->placeholder('Nothing')
                    ->wrap(),
            ])
            ->recordActions([
                Action::make('assign')
                    ->label('Assign to customer')
                    ->icon('heroicon-o-user-plus')
                    ->button()
                    ->visible(fn () => CustomerResource::canManage())
                    ->modalHeading(fn (DebtToReview $record) => 'Who owes ₦'.number_format($record->owed(), 2).'?')
                    ->modalDescription(fn (DebtToReview $record) => 'Sale '.$record->sale->reference
                        .(self::sent($record) ? '. Written at the till: '.self::sent($record).'.' : '.')
                        .' The debt moves to the customer you pick.')
                    ->modalSubmitActionLabel('Assign debt')
                    ->schema(fn () => [$this->customerField()])
                    ->action(fn (DebtToReview $record, array $data) => $this->assign($record, (int) $data['customer_id'])),
            ]);
    }

    private function customerField(): Select
    {
        $listed = $this->customers()->orderBy('name')->limit(self::LISTED + 1)->get(['id', 'name', 'phone']);
        $all = $listed->count() <= self::LISTED;

        return Select::make('customer_id')
            ->label('Customer')
            ->helperText('Search by name or phone, or press + to add someone new.')
            ->required()
            ->searchable()
            ->options(self::labels($listed))
            ->extraAttributes(['x-on:input.capture' => self::TIDY_NUMBER])
            // Asked of the server only by a shop with more than the page holds.
            ->searchDebounce(300)
            ->getSearchResultsUsing($all ? null : fn (string $search) => self::labels($this->customers()
                ->matching($search)->orderBy('name')->limit(30)->get()))
            ->getOptionLabelUsing(fn ($value) => ($c = $this->customers()->find($value)) ? self::label($c) : null)
            ->createOptionForm([
                TextInput::make('name')->required()->maxLength(100),
                TextInput::make('phone')->label('Phone number')->tel()->required()->maxLength(20)
                    ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                        if ($problem = PosCustomer::phoneProblem($value)) {
                            $fail($problem);
                        }
                    }),
                TextInput::make('email')->label('Email (optional)')->email()->maxLength(100),
            ])
            // A number the shop already has is that customer, not a second one.
            ->createOptionUsing(fn (array $data) => (SaleCustomer::match($this->vendorId(), null, $data['phone'])
                ?? PosCustomer::create(['vendor_id' => $this->vendorId()] + $data))->id);
    }

    private function assign(DebtToReview $record, int $customerId): void
    {
        // The button is hidden from everyone else; this is what stops them.
        abort_unless(CustomerResource::canManage(), 403);

        $customer = $this->customers()->find($customerId);

        try {
            app(AssignDebtToCustomerAction::class)->execute(
                $record,
                $customer ?? throw new RuntimeException('Choose one of this shop\'s customers.'),
                auth()->user(),
            );
        } catch (RuntimeException $e) {
            Notification::make()->title('Not assigned')->body($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title("Debt assigned to {$customer->name}")->success()->send();
        $this->dispatch('debt-assigned');
    }

    /** Only people who can be asked for the money: a debt needs a phone number. */
    private function customers()
    {
        return PosCustomer::query()->where('vendor_id', $this->vendorId())->whereNotNull('phone')->where('phone', '!=', '');
    }

    private function vendorId(): int
    {
        return (int) filament()->getTenant()->id;
    }

    /** @return array<int, string> */
    private static function labels(Collection $customers): array
    {
        return $customers->mapWithKeys(fn (PosCustomer $c) => [$c->id => self::label($c)])->all();
    }

    private static function label(PosCustomer $customer): string
    {
        return "{$customer->name} · {$customer->phone}";
    }

    private static function sent(DebtToReview $record): ?string
    {
        return collect([$record->sent_name, $record->sent_phone])->filter()->implode(' · ') ?: null;
    }
}
