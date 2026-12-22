<?php

namespace App\Systems\Procurement\Filament\Resources\Receipts;

use App\Link\Refs;
use App\Systems\Procurement\Models\Receipt;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;

class ReceiptResource extends Resource
{
    protected static ?string $model = Receipt::class;

    protected static ?string $modelLabel = 'goods received';

    protected static ?string $pluralModelLabel = 'goods received';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static string|\UnitEnum|null $navigationGroup = 'Buying';

    protected static ?int $navigationSort = 2;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('receipt_number')->label('Receipt')->searchable()->sortable()->weight('semibold'),
            TextColumn::make('purchaseOrder.po_number')->label('PO number')->searchable(),
            TextColumn::make('purchaseOrder.supplier.name')->label('Supplier'),
            TextColumn::make('purchaseOrder.location_ref')->label('Delivered to')->formatStateUsing(fn ($state) => Refs::name('procurement', 'location', $state)),
            TextColumn::make('supplier_document')->label('Supplier document')->searchable(),
            TextColumn::make('total_cost')->label('Good units')->money('MYR', locale: 'ms_MY')->alignEnd(),
            TextColumn::make('defective_cost')->label('Defective units')->money('MYR', locale: 'ms_MY')->alignEnd()
                ->color(fn ($state) => (float) $state > 0 ? 'danger' : null),
            TextColumn::make('received_at')->dateTime()->sortable(),
            TextColumn::make('received_by_name')->label('Received by')->placeholder('—')->toggleable(),
        ])->modifyQueryUsing(fn ($query) => $query->with('purchaseOrder.supplier'))
            ->filters([Filter::make('defects')->label('With defective units')->query(fn ($query) => $query->where('defective_cost', '>', 0))])
            ->defaultSort('received_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListReceipts::route('/')];
    }
}
