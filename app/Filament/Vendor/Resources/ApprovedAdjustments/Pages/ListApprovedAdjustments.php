<?php

declare(strict_types=1);

namespace App\Filament\Vendor\Resources\ApprovedAdjustments\Pages;

use App\Filament\Vendor\Resources\ApprovedAdjustments\ApprovedAdjustmentResource;
use Filament\Resources\Pages\ListRecords;

class ListApprovedAdjustments extends ListRecords
{
    protected static string $resource = ApprovedAdjustmentResource::class;

    public function getSubheading(): ?string
    {
        return 'Every count that changed stock: who counted it, who recounted it, who approved it and why. "Approved own count" marks one approved by the person who counted it.';
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
