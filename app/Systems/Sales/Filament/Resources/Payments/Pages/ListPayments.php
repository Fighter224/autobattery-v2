<?php

namespace App\Systems\Sales\Filament\Resources\Payments\Pages;

use App\Systems\Sales\Filament\Resources\Payments\PaymentResource;
use Filament\Resources\Pages\ListRecords;

class ListPayments extends ListRecords
{
    protected static string $resource = PaymentResource::class;

    protected ?string $subheading = 'Recorded with "Take payment" on an invoice.';
}
