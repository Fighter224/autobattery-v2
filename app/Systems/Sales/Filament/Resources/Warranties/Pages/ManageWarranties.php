<?php

namespace App\Systems\Sales\Filament\Resources\Warranties\Pages;

use App\Filament\ListTabs;
use App\Systems\Sales\Filament\Resources\Warranties\WarrantyResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageWarranties extends ManageRecords
{
    use ListTabs;

    protected static string $resource = WarrantyResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New warranty plan')];
    }

    protected function tabChoices(): array
    {
        return self::activeChoices();
    }
}
