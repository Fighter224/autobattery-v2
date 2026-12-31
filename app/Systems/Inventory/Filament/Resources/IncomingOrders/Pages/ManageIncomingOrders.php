<?php

namespace App\Systems\Inventory\Filament\Resources\IncomingOrders\Pages;

use App\Filament\ListTabs;
use App\Systems\Inventory\Filament\Resources\IncomingOrders\IncomingOrderResource;
use Filament\Resources\Pages\ManageRecords;

class ManageIncomingOrders extends ManageRecords
{
    use ListTabs;

    protected static string $resource = IncomingOrderResource::class;

    protected ?string $subheading = 'Orders Procurement placed with suppliers, waiting at each location. When the goods arrive, receive them here: good units go into stock, defective ones are sent back to the supplier.';

    /** What still has to be received is the work here. */
    protected function firstTab(): string
    {
        return 'open';
    }
}
