<?php

namespace App\Systems\Procurement\Filament\Resources\Suppliers;

use App\Link\Refs;
use App\Systems\Procurement\Actions\SupplierPrices;
use App\Systems\Procurement\Filament\Resources\Defects\DefectResource;
use App\Systems\Procurement\Models\Supplier;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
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
            TextColumn::make('name')->searchable()->sortable()->weight('semibold')->description(fn (Supplier $r) => $r->email),
            TextColumn::make('contact')->searchable()->placeholder('—')->description(fn (Supplier $r) => $r->phone),
            TextColumn::make('payment_terms_days')->label('Terms')->suffix(' days')->placeholder('—')->alignEnd(),
            TextColumn::make('products_count')->counts(['products' => fn ($q) => $q->where('active', true)])->label('Products')->alignEnd(),
            TextColumn::make('purchase_orders_count')->counts('purchaseOrders')->label('Orders')->alignEnd(),
            TextColumn::make('defects')->label('Defective this year')->alignEnd()
                ->state(fn (Supplier $r) => self::defectsKnown() ? (int) $r->defects()->where('received_at', '>=', now()->startOfYear())->sum('defective_qty') : 'Inventory is offline')
                ->description(fn (Supplier $r) => ($n = (int) $r->defects()->where('replacement', 'waiting')->sum('owed')) > 0 ? "$n waiting" : null)
                ->url(fn (Supplier $r) => DefectResource::getUrl(parameters: ['tab' => 'all', 'filters' => ['supplier_id' => ['value' => $r->id]]])),
            IconColumn::make('active')->boolean(),
        ])->recordActions([
            Action::make('prices')->label('Products & prices')->icon('heroicon-o-tag')
                ->url(fn (Supplier $r) => self::getUrl('prices', ['record' => $r])),
            EditAction::make()->using(fn (Supplier $record, array $data) => SupplierPrices::telling($record->products()->pluck('product_ref')->all(),
                fn () => $record->update($data))), // a supplier switched off or on can change what batteries cost
        ])->defaultSort('name');
    }

    /** Defects are counted by Inventory. */
    private static function defectsKnown(): bool
    {
        Refs::all('procurement', 'defect');

        return ! Refs::isOff('defect');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageSuppliers::route('/'), 'prices' => Pages\ManageSupplierProducts::route('/{record}/prices')];
    }
}
