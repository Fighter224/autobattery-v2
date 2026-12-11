<?php

namespace App\Systems\Inventory\Filament\Resources\StockBalances\Pages;

use App\Systems\Inventory\Filament\Resources\StockBalances\StockBalanceResource;
use Filament\Resources\Pages\ListRecords;

class ListStockBalances extends ListRecords
{
    protected static string $resource = StockBalanceResource::class;

    protected ?string $subheading = 'Stock of each product at each location. Goods received in Procurement add stock; invoices issued in Sales remove it.';
}
