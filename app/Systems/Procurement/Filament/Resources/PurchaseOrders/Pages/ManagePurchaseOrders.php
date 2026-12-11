<?php

namespace App\Systems\Procurement\Filament\Resources\PurchaseOrders\Pages;

use App\Support\Numbers;
use App\Support\Staff;
use App\Systems\Procurement\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Systems\Procurement\Models\PurchaseOrder;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePurchaseOrders extends ManageRecords
{
    protected static string $resource = PurchaseOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New purchase order')->modalWidth('5xl')
            ->mutateDataUsing(fn (array $data) => $data + [
                'po_number' => Numbers::next(PurchaseOrder::class, 'po_number', 'PO'), 'status' => 'draft', 'created_by' => Staff::id(),
            ])];
    }
}
