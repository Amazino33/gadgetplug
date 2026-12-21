<?php

namespace App\Filament\Vendor\Resources\Products\Pages;

use App\Filament\Vendor\Resources\Products\Pages\Concerns\ConfiguresProductPage;
use App\Filament\Vendor\Resources\Products\ProductResource;
use App\Filament\Vendor\Resources\Products\Schemas\ProductForm;
use App\Services\ActiveStore;
use App\Services\FreePlan\FreePlanLimits;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreateProduct extends CreateRecord
{
    use ConfiguresProductPage;

    protected static string $resource = ProductResource::class;

    public function mount(): void
    {
        // A free shop at its cap is told so before it fills the form in.
        // Product::creating refuses the save regardless; this is the courtesy.
        $vendor = filament()->getTenant();

        if ($vendor && FreePlanLimits::productLimitReached($vendor)) {
            Notification::make()
                ->title(FreePlanLimits::productLimitMessage())
                ->warning()
                ->persistent()
                ->send();

            $this->redirect(ProductResource::getUrl('index'));

            return;
        }

        parent::mount();
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $manual = (bool) ($data['sku_manual'] ?? false) || ProductForm::skuIsManual();

        $data = ProductForm::stripTransientFields($data);
        $data['vendor_id'] = filament()->getTenant()->id;

        // The SKU on screen while typing is only a preview. Unless the vendor
        // chose to write their own, it is dropped here and Product::saving()
        // generates the real one — so two products created at once never share
        // a preview.
        if (! $manual) {
            unset($data['sku']);
        }

        // The home-store field is only shown to the owner. For anyone else the
        // product is homed in the branch they are working in — never left
        // without one, since ProductObserver opens its stock row there.
        $data['store_id'] ??= ActiveStore::currentId();

        // Staff choose from their own branches only. The form offers no other,
        // but a tampered request could name one; it is refused here rather
        // than trusted.
        // Null (someone assigned to no branch) is left as before: the observer
        // homes it in the default store.
        if ($data['store_id'] !== null && ! array_key_exists((int) $data['store_id'], ProductForm::homeStoreOptions())) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'data.store_id' => 'You are not assigned to that branch.',
            ]);
        }

        return $data;
    }

    protected function afterCreate(): void
    {
        $this->syncDefaultUnit();
    }

    protected function getFormActions(): array
    {
        return [
            parent::getCreateFormAction()->label('Save'),
            parent::getCreateAnotherFormAction()->label('Save & Add Another'),
            $this->getCancelFormAction(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
