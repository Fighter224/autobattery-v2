<?php

namespace App\Systems\Inventory\Filament\Resources\StockMovements\Pages;

use App\Filament\ListTabs;
use App\Systems\Inventory\Filament\Resources\StockMovements\StockMovementResource;
use App\Systems\Inventory\Models\StockMovement;
use Filament\Resources\Pages\ListRecords;

class ListStockMovements extends ListRecords
{
    use ListTabs;

    protected static string $resource = StockMovementResource::class;

    protected ?string $subheading = 'Every change to stock, newest first. Movements from Procurement and Sales arrive through the data link.';

    protected function tabChoices(): array
    {
        return self::choicesOf('movement_type', StockMovement::TYPES);
    }
}
