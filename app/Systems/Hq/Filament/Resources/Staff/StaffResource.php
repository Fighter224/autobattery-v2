<?php

namespace App\Systems\Hq\Filament\Resources\Staff;

use App\Models\Logins\HqUser;
use App\Support\Act;
use App\Systems\Hq\Models\Location;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class StaffResource extends Resource
{
    protected static ?string $model = HqUser::class;

    protected static ?string $slug = 'staff';

    protected static ?string $modelLabel = 'staff member';

    protected static ?string $pluralModelLabel = 'staff';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static string|\UnitEnum|null $navigationGroup = 'Directory';

    protected static ?int $navigationSort = 2;

    public const ROLES = [
        'admin' => 'Admin (every system)', 'manager' => 'Manager (every system)', 'storekeeper' => 'Storekeeper (Procurement, Inventory)',
        'cashier' => 'Cashier (Sales)', 'accountant' => 'Accountant (Accounting)',
    ];

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('email')->email()->required()->maxLength(255)->unique(ignoreRecord: true),
            TextInput::make('password')->password()->revealable()->minLength(8)
                ->required(fn (string $operation) => $operation === 'create')
                ->dehydrated(fn ($state) => filled($state))
                ->helperText(fn (string $operation) => $operation === 'edit' ? 'Leave empty to keep the current password.' : 'At least 8 characters.'),
            Select::make('role')->options(self::ROLES)->required()->native(false)->helperText('Decides which systems this person can sign in to.'),
            Select::make('location_id')->label('Works at')->options(fn () => Location::where('active', true)->orderBy('code')->get()->mapWithKeys(fn ($l) => [$l->id => "$l->code · $l->name"]))
                ->searchable()->helperText('Sales and Inventory use this as the default location.'),
            Toggle::make('active')->default(true)->helperText('Inactive staff cannot sign in to any system.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->searchable()->sortable()->weight('semibold'),
            TextColumn::make('email')->searchable(),
            TextColumn::make('role')->badge()->formatStateUsing(fn ($state) => ucfirst($state)),
            TextColumn::make('location.name')->label('Works at')->placeholder('—'),
            IconColumn::make('active')->boolean(),
        ])->filters([
            SelectFilter::make('location_id')->label('Location')->relationship('location', 'name')->searchable(),
            TernaryFilter::make('active')->placeholder('All')->trueLabel('Active')->falseLabel('Inactive'),
        ])->recordActions([
            // The database refuses to lose its last admin (trigger users_keep_one_admin_update).
            EditAction::make()->successNotification(null)->using(fn (HqUser $record, array $data) => Act::run(fn () => tap($record)->update($data), 'Saved')),
        ])->defaultSort('name');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageStaff::route('/')];
    }
}
