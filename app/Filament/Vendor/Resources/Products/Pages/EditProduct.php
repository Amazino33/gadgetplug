<?php

namespace App\Filament\Vendor\Resources\Products\Pages;

use App\Filament\Vendor\Resources\Products\Pages\Concerns\ConfiguresProductPage;
use App\Filament\Vendor\Resources\Products\ProductResource;
use App\Filament\Vendor\Resources\Products\Schemas\ProductForm;
use App\Filament\Vendor\Pages\StockAdjustment;
use App\Services\Products\ProductRemoval;
use App\Support\Quantity;
use App\Support\Visibility;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditProduct extends EditRecord
{
    use ConfiguresProductPage;

    protected static string $resource = ProductResource::class;

    // Archiving lives here rather than as a third button in the form's status
    // control: it is a different kind of decision from draft-vs-live (it pulls
    // the product out of every channel and report at once), it deserves a
    // confirmation, and it is meaningless while creating a product — which is
    // why CreateProduct has no equivalent.
    //
    // Reaching this page already requires edit_products (ProductResource::
    // canEdit), so neither action needs its own permission check.
    protected function getHeaderActions(): array
    {
        return [
            // Draft/Published lives here rather than in the form: it is a
            // decision about the product, made on its own, not a field to fill
            // in alongside the price. (The create form keeps it as a field,
            // since a new product has no header to put it in.) Hidden while
            // archived - Restore is the way back from there.
            Action::make('publish')
                ->label('Publish')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn (): bool => $this->record->status === 'draft')
                ->action(fn () => $this->setStatus('published', 'Product published.')),

            Action::make('unpublish')
                ->label('Move to draft')
                ->icon('heroicon-o-pencil-square')
                ->color('gray')
                ->visible(fn (): bool => $this->record->status === 'published')
                ->action(fn () => $this->setStatus('draft', 'Product moved to draft.')),

            Action::make('archive')
                ->label('Archive')
                ->icon('heroicon-o-archive-box')
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading('Archive this product?')
                ->modalDescription('It stops showing on the storefront and at the till, and drops out of restock and inventory reports. Its stock and sales history stay intact, and you can restore it at any time.')
                ->modalSubmitActionLabel('Archive')
                ->visible(fn (): bool => $this->record->status !== 'archived')
                ->action(function (): void {
                    $this->record->update(['status' => 'archived']);
                    $this->refreshFormData(['status']);

                    Notification::make()
                        ->title('Product archived.')
                        ->body('It is now hidden from the storefront and the till.')
                        ->success()
                        ->send();
                }),

            // Deliberately returns to draft, never straight to published — a
            // product coming back from the archive gets a deliberate look
            // before it is live to customers again.
            Action::make('restore')
                ->label('Restore')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Restore this product?')
                ->modalDescription('It comes back as a draft, so nothing goes live until you publish it.')
                ->modalSubmitActionLabel('Restore as draft')
                ->visible(fn (): bool => $this->record->status === 'archived')
                ->action(function (): void {
                    $this->record->update(['status' => 'draft']);
                    $this->refreshFormData(['status']);

                    Notification::make()
                        ->title('Product restored as a draft.')
                        ->body('Publish it when you are ready for customers to see it.')
                        ->success()
                        ->send();
                }),

            // Not Filament's DeleteAction: a product with any history is
            // archived instead (ProductRemoval), and the pop-up says which
            // before anything happens.
            Action::make('delete')
                ->label('Delete')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->visible(fn (): bool => ProductResource::canDelete($this->record))
                ->requiresConfirmation()
                ->modalHeading(fn (): string => $this->removalLine()['action'] === ProductRemoval::DELETE
                    ? 'Delete this product?'
                    : 'This product will be archived, not deleted')
                ->modalDescription(fn (): string => $this->removalDescription())
                ->modalSubmitActionLabel(fn (): string => match ($this->removalLine()['action']) {
                    ProductRemoval::DELETE => 'Delete permanently',
                    ProductRemoval::ARCHIVE => 'Archive',
                    default => 'OK',
                })
                ->schema(fn (): array => $this->removalLine()['stock'] > 0 && StockAdjustment::canAccess()
                    ? [Toggle::make('write_off')->label('Write the stock off as well (a stock adjustment, dated today)')->default(false)]
                    : [])
                ->action(function (array $data): void {
                    $result = app(ProductRemoval::class)->remove(
                        collect([$this->record]),
                        (bool) ($data['write_off'] ?? false) && StockAdjustment::canAccess(),
                        auth()->id(),
                    );

                    if ($result['deleted'] > 0) {
                        Notification::make()->title('Product deleted.')->success()->send();
                        $this->redirect(ProductResource::getUrl('index'));

                        return;
                    }

                    if ($result['failed'] !== []) {
                        Notification::make()->title('The product could not be changed. Try again.')->danger()->send();

                        return;
                    }

                    $this->record->refresh();
                    $this->refreshFormData(['status']);

                    Notification::make()
                        ->title('Product archived and kept for your records.')
                        ->body(trim(($result['written_off'] > 0 ? Quantity::format($result['written_off'], true).' units of stock written off. ' : '').'Use Restore to bring it back.'))
                        ->success()
                        ->send();
                }),
        ];
    }

    /** @var array<string, mixed>|null What Delete would do to this product, worked out once per request. */
    private ?array $removalLine = null;

    private function removalLine(): array
    {
        return $this->removalLine ??= app(ProductRemoval::class)->plan(collect([$this->record]))[0];
    }

    private function removalDescription(): string
    {
        $line = $this->removalLine();

        if ($line['action'] === ProductRemoval::DELETE) {
            return 'It has never been sold, bought, counted or stocked, so it is removed for good. This cannot be undone.';
        }

        $why = 'It has history ('.implode(', ', $line['reasons']).'), so it is kept for your records: '
            .($line['action'] === ProductRemoval::KEEP ? 'it is already archived and stays that way.' : 'hidden from the till, the shop and the reports, and back with Restore at any time.');

        if ($line['stock'] > 0) {
            $worth = Visibility::stockValue() && $line['stock_value'] > 0 ? ' (₦'.number_format($line['stock_value']).' at cost)' : '';
            $why .= ' There are still '.Quantity::format($line['stock'], true)." in stock{$worth}. Archiving leaves that stock on record; write it off if it is gone or cannot be sold.";
        }

        return $why;
    }

    private function setStatus(string $status, string $title): void
    {
        $this->record->update(['status' => $status]);
        $this->refreshFormData(['status']);

        Notification::make()->title($title)->success()->send();
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // Which unit the till opens the product in, as the form's radio
        // expresses it: 'base', or 'unit:{name}' for a bigger one.
        $default = $this->record->units()->find($this->record->default_unit_id);

        $data['default_unit_choice'] = ($default && ! $default->is_base) ? 'unit:'.$default->name : 'base';

        $data['images'] = $this->record
            ->getMedia('product-images')
            ->pluck('uuid')
            ->toArray();

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return ProductForm::stripTransientFields($data);
    }

    protected function afterSave(): void
    {
        $this->syncDefaultUnit();
    }
}
