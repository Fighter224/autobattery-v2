<?php

namespace App\Systems\Sales\Filament\Resources\Invoices\Pages;

use App\Support\Numbers;
use App\Support\Staff;
use App\Systems\Sales\Actions\Invoices;
use App\Systems\Sales\Filament\Pages\NewSale;
use App\Systems\Sales\Filament\Resources\Invoices\InvoiceResource;
use App\Systems\Sales\Models\Invoice;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageInvoices extends ManageRecords
{
    protected static string $resource = InvoiceResource::class;

    protected ?string $subheading = 'Every sale. Use New sale at the counter; a draft invoice is for a quotation the customer may accept later.';

    protected function getHeaderActions(): array
    {
        return [Action::make('newSale')->label('New sale')->icon('heroicon-o-shopping-cart')->url(NewSale::getUrl()),
            CreateAction::make()->label('Draft invoice (quotation)')->color('gray')->modalWidth('6xl')
                ->mutateDataUsing(fn (array $data) => $data + [
                    'invoice_number' => Numbers::next(Invoice::class, 'invoice_number', Invoice::numberPrefix($data['location_ref'] ?? null)), 'status' => 'draft', 'created_by' => Staff::id(),
                ])
                ->after(fn (Invoice $record) => Invoices::recalculate($record))];
    }
}
