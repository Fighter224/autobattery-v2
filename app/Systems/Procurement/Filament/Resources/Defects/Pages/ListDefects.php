<?php

namespace App\Systems\Procurement\Filament\Resources\Defects\Pages;

use App\Filament\ListTabs;
use App\Systems\Procurement\Filament\Resources\Defects\DefectResource;
use App\Systems\Procurement\Models\DeliveredLine;
use Filament\Resources\Pages\ListRecords;

class ListDefects extends ListRecords
{
    use ListTabs;

    protected static string $resource = DefectResource::class;

    protected ?string $subheading = 'Defective batteries found when Inventory received a delivery. They are never paid for. The status changes by itself when the replacement arrives.';

    protected function tabChoices(): array
    {
        return self::choicesOf('replacement', DeliveredLine::REPLACEMENT);
    }

    protected function firstTab(): string
    {
        return 'waiting';
    }
}
