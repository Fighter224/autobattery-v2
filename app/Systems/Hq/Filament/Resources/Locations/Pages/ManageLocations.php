<?php

namespace App\Systems\Hq\Filament\Resources\Locations\Pages;

use App\Filament\ListTabs;
use App\Systems\Hq\Filament\Resources\Locations\LocationResource;
use App\Systems\Hq\Models\Location;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageLocations extends ManageRecords
{
    use ListTabs;

    protected static string $resource = LocationResource::class;

    protected ?string $subheading = 'The list of locations every other system uses. They read it from here, so changes show straight away.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New location')];
    }

    protected function tabChoices(): array
    {
        return self::choicesOf('location_type', Location::TYPES);
    }
}
