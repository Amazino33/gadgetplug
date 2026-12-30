<?php

namespace App\Filament\Vendor\Resources\Customers\Pages;

use App\Filament\Vendor\Resources\CustomerDebts\CustomerDebtResource;
use App\Filament\Vendor\Resources\Customers\CustomerResource;
use App\Models\PosCustomer;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Services\Customers\CustomerStats;
use App\Services\Pos\CustomerDebtService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Livewire\WithPagination;

/**
 * One customer: who they are, what they have spent and bought, and their account.
 */
class ViewCustomer extends Page
{
    use WithPagination;

    protected static string $resource = CustomerResource::class;

    protected string $view = 'filament.vendor.pages.customer-profile';

    /**
     * The id, not the model — Livewire binds the route parameter to a public
     * property of the same name, as on ViewCustomerDebt.
     */
    public int $customerId;

    #[Url]
    public string $tab = 'purchases';

    public function mount(int|string $record): void
    {
        // Resolved through this shop's own customers, so another shop's
        // customer is a 404 rather than a page.
        $this->customerId = $this->resolveCustomer((int) $record)->id;

        if (! array_key_exists($this->tab, $this->tabs())) {
            $this->tab = 'purchases';
        }
    }

    public function setTab(string $tab): void
    {
        if (array_key_exists($tab, $this->tabs())) {
            $this->tab = $tab;
            $this->resetPage();
        }
    }

    /** @return array<string, string> */
    public function tabs(): array
    {
        // Loyalty arrives with the points phase; Account is gated by the
        // credit-sales setting from the debts phase on.
        return [
            'purchases' => 'Purchases',
            'items'     => 'Top items bought',
            'account'   => 'Account',
        ];
    }

    private function resolveCustomer(int $id): PosCustomer
    {
        $customer = CustomerStats::find((int) filament()->getTenant()->id, $id);

        abort_if($customer === null, 404);

        return $customer;
    }

    protected function customer(): PosCustomer
    {
        return once(fn () => $this->resolveCustomer($this->customerId));
    }

    public function getTitle(): string|Htmlable
    {
        return $this->customer()->name;
    }

    public function getBreadcrumbs(): array
    {
        return [
            CustomerResource::getUrl('index') => 'Customers',
            $this->customer()->name,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('edit')
                ->label('Edit')
                ->icon('heroicon-o-pencil-square')
                ->visible(fn () => CustomerResource::canManage())
                ->fillForm(fn () => $this->customer()->only([
                    'name', 'phone', 'email', 'shop_location', 'address', 'notes', 'is_active',
                ]))
                ->schema(fn () => CustomerResource::formComponents())
                // The form's phone rule looks for the record being edited here.
                ->record(fn () => $this->customer())
                ->action(function (array $data) {
                    PosCustomer::whereKey($this->customerId)->firstOrFail()->update($data);
                    Notification::make()->success()->title('Saved')->send();
                }),

            Action::make('debt')
                ->label('Collect payment')
                ->icon('heroicon-o-banknotes')
                ->color('danger')
                ->url(fn () => CustomerDebtResource::getUrl('view', ['record' => $this->customerId]))
                ->visible(fn () => (float) $this->customer()->amount_owed > 0 && CustomerDebtResource::canAccess()),

            CustomerResource::deleteAction(DeleteAction::make())
                ->record(fn () => PosCustomer::find($this->customerId))
                ->visible(fn () => CustomerResource::canDeleteCustomers())
                ->successRedirectUrl(CustomerResource::getUrl('index')),
        ];
    }

    /** @return array<string, mixed> */
    public function getViewData(): array
    {
        $customer = $this->customer();

        return [
            'customer' => $customer,
            'average'  => $customer->visits > 0 ? (float) $customer->total_spent / $customer->visits : null,
            'sales'    => $this->tab === 'purchases' ? $this->sales() : null,
            'items'    => $this->tab === 'items' ? $this->topItems() : null,
            'summary'  => $this->tab === 'account' ? app(CustomerDebtService::class)->summary($this->customerId) : null,
            'history'  => $this->tab === 'account' ? app(CustomerDebtService::class)->history($this->customerId) : null,
        ];
    }

    /** Every sale to this customer, newest first — voided ones too, marked as such. */
    private function sales()
    {
        return PosSale::query()
            ->where('vendor_id', filament()->getTenant()->id)
            ->where('customer_id', $this->customerId)
            ->withCount('items')
            ->withSum('returns as returned_amount', 'refund_amount')
            ->with('store:id,name')
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->paginate(15);
    }

    /**
     * What they buy most, by money spent, from the sales that count.
     *
     * Returned goods are not taken off here — a return is recorded against
     * the sale, not the line — so this is what they chose to buy.
     *
     * @return Collection<int, object>
     */
    private function topItems(): Collection
    {
        return PosSaleItem::query()
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
            ->where('pos_sales.vendor_id', filament()->getTenant()->id)
            ->where('pos_sales.customer_id', $this->customerId)
            ->whereIn('pos_sales.status', PosCustomer::COUNTED_SALE_STATUSES)
            ->groupBy('pos_sale_items.product_id')
            ->selectRaw('pos_sale_items.product_id, MAX(pos_sale_items.product_name) as product_name, SUM(pos_sale_items.quantity) as quantity, SUM(pos_sale_items.total) as amount, COUNT(DISTINCT pos_sales.id) as times, MAX(pos_sales.completed_at) as last_bought')
            ->orderByDesc('amount')
            ->limit(15)
            ->get();
    }
}
