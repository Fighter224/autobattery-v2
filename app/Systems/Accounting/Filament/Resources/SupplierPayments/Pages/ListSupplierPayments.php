<?php

namespace App\Systems\Accounting\Filament\Resources\SupplierPayments\Pages;

use App\Systems\Accounting\Filament\Resources\SupplierPayments\SupplierPaymentResource;
use Filament\Resources\Pages\ListRecords;

class ListSupplierPayments extends ListRecords
{
    protected static string $resource = SupplierPaymentResource::class;

    protected ?string $subheading = 'Recorded with "Pay" on a supplier bill.';
}
