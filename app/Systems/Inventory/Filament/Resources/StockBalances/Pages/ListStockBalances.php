<?php

namespace App\Systems\Inventory\Filament\Resources\StockBalances\Pages;

use App\Filament\ListTabs;
use App\Systems\Inventory\Filament\Resources\StockBalances\StockBalanceResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListStockBalances extends ListRecords
{
    use ListTabs;

    protected static string $resource = StockBalanceResource::class;

    protected ?string $subheading = 'Stock of each product at each location. Goods received in Procurement add stock; invoices issued in Sales remove it.';

    protected function tabChoices(): array
    {
        return [
            'low' => ['Low stock', fn (Builder $query) => $query->where('reorder_level', '>', 0)->whereColumn('on_hand', '<=', 'reorder_level')],
            'none' => ['None left', fn (Builder $query) => $query->where('on_hand', '<=', 0)],
        ];
    }
}
