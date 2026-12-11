<?php

namespace App\Systems\Accounting\Filament\Resources\SupplierBills\Pages;

use App\Support\Staff;
use App\Systems\Accounting\Filament\Resources\SupplierBills\SupplierBillResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageSupplierBills extends ManageRecords
{
    protected static string $resource = SupplierBillResource::class;

    protected ?string $subheading = 'Bills from suppliers. Deliveries recorded in Procurement arrive here to be billed.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New supplier bill')->modalWidth('3xl')
            ->mutateDataUsing(fn (array $data) => $data + ['status' => 'unpaid', 'paid_amount' => 0, 'recorded_by' => Staff::id()])];
    }
}
