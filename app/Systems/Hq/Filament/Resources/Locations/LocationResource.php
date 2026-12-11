<?php

namespace App\Systems\Hq\Filament\Resources\Locations;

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

class LocationResource extends Resource
{
    protected static ?string $model = Location::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-map-pin';

    protected static string|\UnitEnum|null $navigationGroup = 'Directory';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('code')->required()->maxLength(40)->unique(ignoreRecord: true)->helperText('Short code, e.g. R003JHN.'),
            TextInput::make('name')->required()->maxLength(150),
            Select::make('location_type')->label('Type')->options(Location::TYPES)->required()->native(false),
            TextInput::make('city')->maxLength(100),
            Toggle::make('active')->default(true)->helperText('Inactive locations cannot be chosen on new documents in any system.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('code')->searchable()->sortable()->weight('semibold'),
            TextColumn::make('name')->searchable()->sortable(),
            TextColumn::make('location_type')->label('Type')->badge()->formatStateUsing(fn ($state) => Location::TYPES[$state] ?? $state),
            TextColumn::make('city')->searchable()->sortable()->placeholder('—'),
            TextColumn::make('staff_count')->counts('staff')->label('Staff')->alignEnd(),
            IconColumn::make('active')->boolean(),
        ])->filters([
            SelectFilter::make('location_type')->label('Type')->options(Location::TYPES),
            TernaryFilter::make('active'),
        ])->recordActions([EditAction::make()])->defaultSort('code');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageLocations::route('/')];
    }
}
