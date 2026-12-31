<?php

namespace App\Systems\Accounting\Filament\Resources\OperatingExpenses\Pages;

use App\Filament\ListTabs;
use App\Support\Staff;
use App\Systems\Accounting\Actions\Bills;
use App\Systems\Accounting\Filament\Resources\OperatingExpenses\OperatingExpenseResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageOperatingExpenses extends ManageRecords
{
    use ListTabs;

    protected static string $resource = OperatingExpenseResource::class;

    protected ?string $subheading = 'Running costs of each location. A manager approves each expense before it counts.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New expense')
            ->using(fn (CreateAction $action, array $data) => OperatingExpenseResource::withPicture($action, $data,
                fn (array $data, ?string $path) => Bills::submitExpense($data, Staff::id(), $path)))];
    }
}
