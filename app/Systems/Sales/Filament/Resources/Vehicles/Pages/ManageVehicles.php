<?php

namespace App\Systems\Sales\Filament\Resources\Vehicles\Pages;

use App\Systems\Sales\Filament\Resources\Vehicles\VehicleResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageVehicles extends ManageRecords
{
    protected static string $resource = VehicleResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New vehicle')];
    }
}
