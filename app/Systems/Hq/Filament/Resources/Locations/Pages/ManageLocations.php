<?php

namespace App\Systems\Hq\Filament\Resources\Locations\Pages;

use App\Systems\Hq\Filament\Resources\Locations\LocationResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageLocations extends ManageRecords
{
    protected static string $resource = LocationResource::class;

    protected ?string $subheading = 'The list of locations every other system uses. Changes reach them at the next sync.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New location')];
    }
}
