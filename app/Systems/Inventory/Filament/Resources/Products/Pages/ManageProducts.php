<?php

namespace App\Systems\Inventory\Filament\Resources\Products\Pages;

use App\Systems\Inventory\Filament\Resources\Products\ProductResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageProducts extends ManageRecords
{
    protected static string $resource = ProductResource::class;

    protected ?string $subheading = 'The product list Procurement orders from and Sales sells from. Changes reach them at the next sync.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New product')];
    }
}
