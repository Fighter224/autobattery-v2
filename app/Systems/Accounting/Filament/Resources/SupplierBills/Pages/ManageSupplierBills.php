<?php

namespace App\Systems\Accounting\Filament\Resources\SupplierBills\Pages;

use App\Systems\Accounting\Filament\Resources\SupplierBills\SupplierBillResource;
use Filament\Resources\Pages\ManageRecords;

/** No "New supplier bill" button: every bill comes from a delivery received in Inventory, through Procurement. */
class ManageSupplierBills extends ManageRecords
{
    protected static string $resource = SupplierBillResource::class;

    protected ?string $subheading = 'Bills from suppliers. Each delivery received in Inventory arrives here with its bill; defective units get a separate bill, kept as a record and never paid.';
}
