<?php

namespace App\Systems\Sales\Filament\Resources\Customers\Pages;

use App\Systems\Sales\Filament\Resources\Customers\CustomerResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCustomers extends ManageRecords
{
    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New customer')];
    }
}
