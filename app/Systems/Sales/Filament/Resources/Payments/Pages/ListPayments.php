<?php

namespace App\Systems\Sales\Filament\Resources\Payments\Pages;

use App\Filament\ListTabs;
use App\Systems\Sales\Filament\Resources\Payments\PaymentResource;
use App\Systems\Sales\Models\Payment;
use Filament\Resources\Pages\ListRecords;

class ListPayments extends ListRecords
{
    use ListTabs;

    protected static string $resource = PaymentResource::class;

    protected ?string $subheading = 'Recorded with "Take payment" on an invoice.';

    protected function tabChoices(): array
    {
        return self::choicesOf('method', Payment::METHODS);
    }
}
