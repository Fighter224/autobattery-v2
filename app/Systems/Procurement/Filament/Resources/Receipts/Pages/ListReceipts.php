<?php

namespace App\Systems\Procurement\Filament\Resources\Receipts\Pages;

use App\Systems\Procurement\Filament\Resources\Receipts\ReceiptResource;
use Filament\Resources\Pages\ListRecords;

class ListReceipts extends ListRecords
{
    protected static string $resource = ReceiptResource::class;

    protected ?string $subheading = 'Recorded with "Receive goods" on a purchase order.';
}
