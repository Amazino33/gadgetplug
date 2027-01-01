<?php

namespace App\Filament\Vendor\Resources\Categories\Pages;

use App\Filament\Vendor\Resources\Categories\CategoryResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCategories extends ManageRecords
{
    protected static string $resource = CategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Add category')
                ->mutateDataUsing(fn (array $data) => [...$data, 'vendor_id' => filament()->getTenant()->id, 'show_on_home' => false]),
        ];
    }
}
