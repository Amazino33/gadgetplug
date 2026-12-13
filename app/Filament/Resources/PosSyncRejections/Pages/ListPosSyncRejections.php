<?php

declare(strict_types=1);

namespace App\Filament\Resources\PosSyncRejections\Pages;

use App\Filament\Resources\PosSyncRejections\PosSyncRejectionResource;
use Filament\Resources\Pages\ListRecords;

class ListPosSyncRejections extends ListRecords
{
    protected static string $resource = PosSyncRejectionResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
