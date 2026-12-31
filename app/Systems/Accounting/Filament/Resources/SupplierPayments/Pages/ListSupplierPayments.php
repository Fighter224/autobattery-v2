<?php

namespace App\Systems\Accounting\Filament\Resources\SupplierPayments\Pages;

use App\Filament\ListTabs;
use App\Systems\Accounting\Filament\Resources\SupplierPayments\SupplierPaymentResource;
use App\Systems\Accounting\Models\SupplierPayment;
use Filament\Resources\Pages\ListRecords;

class ListSupplierPayments extends ListRecords
{
    use ListTabs;

    protected static string $resource = SupplierPaymentResource::class;

    protected ?string $subheading = 'Recorded with "Pay" on a supplier bill.';

    protected function tabChoices(): array
    {
        return self::choicesOf('method', SupplierPayment::METHODS);
    }
}
