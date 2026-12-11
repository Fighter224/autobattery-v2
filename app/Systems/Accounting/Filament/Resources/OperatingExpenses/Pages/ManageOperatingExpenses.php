<?php

namespace App\Systems\Accounting\Filament\Resources\OperatingExpenses\Pages;

use App\Support\Staff;
use App\Systems\Accounting\Filament\Resources\OperatingExpenses\OperatingExpenseResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageOperatingExpenses extends ManageRecords
{
    protected static string $resource = OperatingExpenseResource::class;

    protected ?string $subheading = 'Running costs of each location. A manager approves each expense before it counts.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New expense')
            ->mutateDataUsing(fn (array $data) => $data + ['status' => 'submitted', 'submitted_by' => Staff::id()])];
    }
}
