<?php

namespace App\Systems\Procurement\Filament\Resources\Suppliers;

use App\Systems\Procurement\Models\Supplier;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class SupplierResource extends Resource
{
    protected static ?string $model = Supplier::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static string|\UnitEnum|null $navigationGroup = 'Suppliers';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(150)->unique(ignoreRecord: true),
            TextInput::make('contact')->label('Contact person')->maxLength(255),
            TextInput::make('phone')->tel()->maxLength(40),
            TextInput::make('email')->email()->maxLength(150),
            TextInput::make('payment_terms_days')->label('Payment terms')->integer()->minValue(0)->maxValue(365)->suffix('days')
                ->helperText('Accounting uses this to set the bill due date.'),
            TextInput::make('lead_time_days')->label('Lead time')->integer()->minValue(0)->maxValue(365)->suffix('days')
                ->helperText('Usual days from order to delivery.'),
            Toggle::make('active')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->searchable()->sortable()->weight('semibold'),
            TextColumn::make('contact')->searchable()->placeholder('—'),
            TextColumn::make('phone')->placeholder('—'),
            TextColumn::make('email')->placeholder('—'),
            TextColumn::make('payment_terms_days')->label('Terms')->suffix(' days')->placeholder('—')->alignEnd(),
            TextColumn::make('products_count')->counts(['products' => fn ($q) => $q->where('active', true)])->label('Products')->alignEnd(),
            TextColumn::make('purchase_orders_count')->counts('purchaseOrders')->label('Orders')->alignEnd(),
            IconColumn::make('active')->boolean(),
        ])->filters([TernaryFilter::make('active')])->recordActions([
            Action::make('prices')->label('Products & prices')->icon('heroicon-o-tag')
                ->url(fn (Supplier $r) => self::getUrl('prices', ['record' => $r])),
            EditAction::make(),
        ])->defaultSort('name');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageSuppliers::route('/'), 'prices' => Pages\ManageSupplierProducts::route('/{record}/prices')];
    }
}
