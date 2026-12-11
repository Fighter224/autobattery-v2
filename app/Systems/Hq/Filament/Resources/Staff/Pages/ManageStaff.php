<?php

namespace App\Systems\Hq\Filament\Resources\Staff\Pages;

use App\Systems\Hq\Filament\Resources\Staff\StaffResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageStaff extends ManageRecords
{
    protected static string $resource = StaffResource::class;

    protected ?string $subheading = 'Staff sign in to every system with the same email and password. Logins are copied to the other systems at the next sync.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New staff member')];
    }
}
