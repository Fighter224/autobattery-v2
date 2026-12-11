<?php

namespace App\Systems\Sales\Filament\Resources\Warranties;

use App\Systems\Sales\Models\Warranty;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class WarrantyResource extends Resource
{
    protected static ?string $model = Warranty::class;

    protected static ?string $modelLabel = 'warranty plan';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static string|\UnitEnum|null $navigationGroup = 'Customers';

    protected static ?int $navigationSort = 6;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(150)->unique(ignoreRecord: true)->placeholder('e.g. Amaron - Petrol'),
            TextInput::make('battery_brand')->label('Battery brand')->required()->maxLength(80),
            TextInput::make('duration_months')->label('Length')->integer()->minValue(1)->required()->suffix('months'),
            TextInput::make('max_mileage_km')->label('Mileage limit')->integer()->minValue(0)->suffix('km'),
            Textarea::make('terms')->required()->columnSpanFull(),
            Toggle::make('active')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->searchable()->sortable()->weight('semibold'),
            TextColumn::make('battery_brand')->label('Brand')->sortable(),
            TextColumn::make('duration_months')->label('Months')->alignEnd(),
            TextColumn::make('max_mileage_km')->label('Mileage limit')->numeric()->suffix(' km')->placeholder('—')->alignEnd(),
            TextColumn::make('items_count')->counts('items')->label('Batteries covered')->alignEnd(),
            IconColumn::make('active')->boolean(),
        ])->filters([TernaryFilter::make('active')])->recordActions([EditAction::make()])->defaultSort('name');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageWarranties::route('/')];
    }
}
