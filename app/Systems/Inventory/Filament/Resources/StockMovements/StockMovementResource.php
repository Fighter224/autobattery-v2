<?php

namespace App\Systems\Inventory\Filament\Resources\StockMovements;

use App\Link\Refs;
use App\Systems\Inventory\Models\StockMovement;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class StockMovementResource extends Resource
{
    protected static ?string $model = StockMovement::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrows-up-down';

    protected static string|\UnitEnum|null $navigationGroup = 'Stock';

    protected static ?int $navigationSort = 2;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('occurred_at')->label('When')->dateTime()->sortable(),
            TextColumn::make('location_ref')->label('Location')->formatStateUsing(fn ($state) => Refs::name('inventory', 'location', $state)),
            TextColumn::make('product.sku')->label('SKU')->searchable(),
            TextColumn::make('movement_type')->label('Type')->badge()->formatStateUsing(fn ($state) => StockMovement::TYPES[$state])
                ->color(fn ($state) => match ($state) {
                    'receipt', 'transfer_in', 'return' => 'success', 'sale', 'transfer_out' => 'warning', default => 'gray'
                }),
            TextColumn::make('quantity')->alignEnd()->color(fn ($state) => $state < 0 ? 'danger' : 'success')->formatStateUsing(fn ($state) => $state > 0 ? "+$state" : $state),
            TextColumn::make('unit_cost')->label('Unit cost')->money('MYR', locale: 'ms_MY')->alignEnd()->placeholder('—'),
            TextColumn::make('source_system')->label('From system')->formatStateUsing(fn ($state) => ucfirst($state))->placeholder('Inventory'),
            TextColumn::make('reference_label')->label('Reference')->searchable()->wrap(),
            TextColumn::make('recorded_by')->label('By')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
        ])->modifyQueryUsing(fn ($query) => $query->with('product'))
            ->filters([
                SelectFilter::make('location_ref')->label('Location')->options(fn () => Refs::options('inventory', 'location'))->searchable(),
                SelectFilter::make('movement_type')->label('Type')->options(StockMovement::TYPES),
                SelectFilter::make('source_system')->label('From system')->options(['procurement' => 'Procurement', 'sales' => 'Sales']),
            ])->defaultSort('occurred_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListStockMovements::route('/')];
    }
}
