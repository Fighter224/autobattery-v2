<?php

namespace App\Systems\Sales\Filament\Resources\Customers\Pages;

use App\Filament\ListTabs;
use App\Systems\Sales\Filament\Resources\Customers\CustomerResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCustomers extends ManageRecords
{
    use ListTabs;

    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New customer')];
    }

    protected function tabChoices(): array
    {
        return self::activeChoices();
    }
}
