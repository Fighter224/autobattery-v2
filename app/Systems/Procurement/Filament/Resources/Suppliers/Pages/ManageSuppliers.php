<?php

namespace App\Systems\Procurement\Filament\Resources\Suppliers\Pages;

use App\Systems\Procurement\Filament\Resources\Suppliers\SupplierResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageSuppliers extends ManageRecords
{
    protected static string $resource = SupplierResource::class;

    protected ?string $subheading = 'Accounting copies this list to record supplier bills.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New supplier')];
    }
}
