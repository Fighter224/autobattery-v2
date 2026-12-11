<?php

namespace App\Systems\Inventory\Filament\Resources\StockMovements\Pages;

use App\Systems\Inventory\Filament\Resources\StockMovements\StockMovementResource;
use Filament\Resources\Pages\ListRecords;

class ListStockMovements extends ListRecords
{
    protected static string $resource = StockMovementResource::class;

    protected ?string $subheading = 'Every change to stock, newest first. Movements from Procurement and Sales arrive through the data link.';
}
