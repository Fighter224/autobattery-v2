<?php

namespace App\Systems\Procurement\Filament\Resources\BatteryCosts\Pages;

use App\Filament\ListTabs;
use App\Support\Staff;
use App\Systems\Procurement\Filament\Resources\BatteryCosts\BatteryCostResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListBatteryCosts extends ListRecords
{
    use ListTabs;

    protected static string $resource = BatteryCostResource::class;

    protected static ?string $title = 'Battery costs';

    public function getSubheading(): ?string
    {
        return 'What each supplier charges for a battery. A purchase order uses the cost of its own supplier; Inventory uses the highest one to suggest the selling price.'
            .(Staff::isManager() ? '' : ' Only managers and admins can change prices.');
    }

    protected function tabChoices(): array
    {
        return ['needs-cost' => ['Needs cost', fn (Builder $query) => $query->withCost(false)], 'has-cost' => ['Has cost', fn (Builder $query) => $query->withCost()]];
    }
}
