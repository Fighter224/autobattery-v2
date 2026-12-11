<?php

namespace App\Systems\Sales\Filament\Resources\Vehicles;

use App\Systems\Sales\Filament\Resources\Customers\CustomerResource;
use App\Systems\Sales\Models\Vehicle;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class VehicleResource extends Resource
{
    protected static ?string $model = Vehicle::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-truck';

    protected static string|\UnitEnum|null $navigationGroup = 'Customers';

    protected static ?int $navigationSort = 4;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('customer_id')->label('Owner')->relationship('customer', 'name')->searchable()->preload()->required()
                ->createOptionForm(CustomerResource::fields()),
            ...self::fields(),
        ]);
    }

    /** Also used to add a vehicle straight from the invoice form. */
    public static function fields(): array
    {
        return [
            TextInput::make('plate_number')->label('Plate number')->required()->maxLength(30)->unique(Vehicle::class, 'plate_number', ignoreRecord: true)
                ->dehydrateStateUsing(fn ($state) => strtoupper(str_replace(' ', '', (string) $state))),
            TextInput::make('car_brand')->label('Car brand')->required()->maxLength(80)->datalist(['Perodua', 'Proton', 'Toyota', 'Honda', 'Nissan', 'Mazda', 'Mitsubishi', 'Hyundai', 'Kia', 'BMW', 'Mercedes-Benz']),
            TextInput::make('car_model')->label('Model')->required()->maxLength(80),
            TextInput::make('year')->integer()->minValue(1970)->maxValue((int) date('Y') + 1),
            Textarea::make('notes')->columnSpanFull(),
            Toggle::make('active')->default(true),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('plate_number')->label('Plate')->searchable()->sortable()->weight('semibold'),
            TextColumn::make('car_brand')->label('Brand')->searchable(),
            TextColumn::make('car_model')->label('Model')->searchable(),
            TextColumn::make('year')->placeholder('—'),
            TextColumn::make('customer.name')->label('Owner')->searchable(),
            TextColumn::make('invoices_count')->counts('invoices')->label('Invoices')->alignEnd(),
        ])->filters([SelectFilter::make('customer_id')->label('Owner')->relationship('customer', 'name')->searchable()])
            ->recordActions([EditAction::make()])->defaultSort('plate_number');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageVehicles::route('/')];
    }
}
