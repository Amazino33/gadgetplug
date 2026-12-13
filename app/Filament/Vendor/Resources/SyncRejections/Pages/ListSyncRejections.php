<?php

declare(strict_types=1);

namespace App\Filament\Vendor\Resources\SyncRejections\Pages;

use App\Filament\Vendor\Resources\SyncRejections\SyncRejectionResource;
use Filament\Resources\Pages\ListRecords;

class ListSyncRejections extends ListRecords
{
    protected static string $resource = SyncRejectionResource::class;

    public function getSubheading(): ?string
    {
        return 'Sales a till rang while offline that the server would not take. Until one gets in, its goods have left with nothing in the reports to show for it.';
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
