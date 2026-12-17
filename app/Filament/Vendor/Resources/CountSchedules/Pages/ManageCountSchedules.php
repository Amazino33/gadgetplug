<?php

declare(strict_types=1);

namespace App\Filament\Vendor\Resources\CountSchedules\Pages;

use App\Filament\Vendor\Resources\CountSchedules\CountScheduleResource;
use App\Services\ActiveStore;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCountSchedules extends ManageRecords
{
    protected static string $resource = CountScheduleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('New count schedule')
                ->mutateDataUsing(fn (array $data) => CountScheduleResource::clean($data) + [
                    'store_id' => ActiveStore::currentId(),
                    'created_by' => auth()->id(),
                ]),
        ];
    }
}
