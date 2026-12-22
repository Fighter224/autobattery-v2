<?php

namespace App\Systems\Procurement\Filament\Resources\Receipts\Pages;

use App\Systems\Procurement\Filament\Resources\Receipts\ReceiptResource;
use Filament\Resources\Pages\ListRecords;

class ListReceipts extends ListRecords
{
    protected static string $resource = ReceiptResource::class;

    protected ?string $subheading = 'Goods received notes (GRN), made when Inventory receives a delivery at the location. Open the purchase order to see good and defective units per product.';
}
