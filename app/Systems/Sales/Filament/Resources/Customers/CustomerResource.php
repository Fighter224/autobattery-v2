<?php

namespace App\Systems\Sales\Filament\Resources\Customers;

use App\Systems\Sales\Filament\Resources\Invoices\InvoiceResource;
use App\Systems\Sales\Filament\Resources\Vehicles\VehicleResource;
use App\Systems\Sales\Models\Customer;
use Filament\Actions\Action;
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

class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected static string|\UnitEnum|null $navigationGroup = 'Customers';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema->components(self::fields());
    }

    /** Also used to add a customer straight from the invoice form. */
    public static function fields(): array
    {
        return [
            TextInput::make('name')->required()->maxLength(150),
            TextInput::make('phone')->tel()->maxLength(40),
            TextInput::make('ic_no')->label('IC number')->maxLength(20),
            TextInput::make('email')->email()->maxLength(255),
            Textarea::make('notes')->columnSpanFull(),
            Toggle::make('active')->default(true),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->searchable()->sortable()->weight('semibold'),
            TextColumn::make('phone')->searchable()->placeholder('—'),
            TextColumn::make('ic_no')->label('IC number')->searchable()->placeholder('—'),
            TextColumn::make('vehicles_count')->counts('vehicles')->label('Vehicles')->alignEnd(),
            TextColumn::make('invoices_count')->counts('invoices')->label('Invoices')->alignEnd(),
            IconColumn::make('active')->boolean(),
        ])->filters([TernaryFilter::make('active')])
            ->recordActions([
                Action::make('vehicles')->icon('heroicon-o-truck')->color('gray')
                    ->url(fn (Customer $r) => VehicleResource::getUrl('index', ['tableFilters' => ['customer_id' => ['value' => $r->id]]])),
                Action::make('invoices')->icon('heroicon-o-document-text')->color('gray')
                    ->url(fn (Customer $r) => InvoiceResource::getUrl('index', ['tableFilters' => ['customer_id' => ['value' => $r->id]]])),
                EditAction::make(),
            ])->defaultSort('name');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageCustomers::route('/')];
    }
}
