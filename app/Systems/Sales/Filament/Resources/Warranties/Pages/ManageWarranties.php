<?php

namespace App\Systems\Sales\Filament\Resources\Warranties\Pages;

use App\Systems\Sales\Filament\Resources\Warranties\WarrantyResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageWarranties extends ManageRecords
{
    protected static string $resource = WarrantyResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New warranty plan')];
    }
}
