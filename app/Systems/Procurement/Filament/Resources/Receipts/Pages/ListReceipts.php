<?php

namespace App\Systems\Procurement\Filament\Resources\Receipts\Pages;

use App\Filament\ListTabs;
use App\Systems\Procurement\Filament\Resources\Receipts\ReceiptResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListReceipts extends ListRecords
{
    use ListTabs;

    protected static string $resource = ReceiptResource::class;

    protected ?string $subheading = 'Goods received notes (GRN), made when Inventory receives a delivery at the location. Click a defective amount to see which batteries.';

    protected function tabChoices(): array
    {
        return [
            'good' => ['All good', fn (Builder $query) => $query->where('defective_cost', '<=', 0)],
            'defects' => ['With defective units', fn (Builder $query) => $query->where('defective_cost', '>', 0)],
        ];
    }
}
