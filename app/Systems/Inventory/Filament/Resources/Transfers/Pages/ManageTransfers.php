<?php

namespace App\Systems\Inventory\Filament\Resources\Transfers\Pages;

use App\Filament\ListTabs;
use App\Support\Numbers;
use App\Systems\Inventory\Filament\Resources\Transfers\TransferResource;
use App\Systems\Inventory\Models\Transfer;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageTransfers extends ManageRecords
{
    use ListTabs;

    protected static string $resource = TransferResource::class;

    protected ?string $subheading = 'Moving stock between locations: request, approve (manager), send, receive.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New transfer')->modalWidth('4xl')->mutateDataUsing(fn (array $data) => $data + [
            'transfer_number' => Numbers::next(Transfer::class, 'transfer_number', 'TRF'), 'status' => 'requested', 'requested_at' => now(),
        ])];
    }
}
