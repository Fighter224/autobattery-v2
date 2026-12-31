<?php

namespace App\Systems\Hq\Filament\Resources\Staff\Pages;

use App\Filament\ListTabs;
use App\Systems\Hq\Filament\Resources\Staff\StaffResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageStaff extends ManageRecords
{
    use ListTabs;

    protected static string $resource = StaffResource::class;

    protected ?string $subheading = 'Staff sign in to every system with the same email and password. The accounts are only kept here: the other systems ask HQ at every sign-in.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New staff member')];
    }

    protected function tabChoices(): array
    {
        return self::choicesOf('role', array_map(fn (string $r) => strtok($r, ' '), StaffResource::ROLES));
    }
}
