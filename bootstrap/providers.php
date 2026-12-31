<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AccountingPanelProvider;
use App\Providers\Filament\HqPanelProvider;
use App\Providers\Filament\InventoryPanelProvider;
use App\Providers\Filament\ProcurementPanelProvider;
use App\Providers\Filament\SalesPanelProvider;

return [
    AppServiceProvider::class,
    HqPanelProvider::class,
    ProcurementPanelProvider::class,
    InventoryPanelProvider::class,
    SalesPanelProvider::class,
    AccountingPanelProvider::class,
];
