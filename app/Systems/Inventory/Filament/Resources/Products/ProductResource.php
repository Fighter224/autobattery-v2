<?php

namespace App\Systems\Inventory\Filament\Resources\Products;

use App\Systems\Inventory\Models\Product;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-battery-100';

    protected static string|\UnitEnum|null $navigationGroup = 'Catalogue';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('sku')->label('SKU')->required()->maxLength(60)->unique(ignoreRecord: true),
            TextInput::make('name')->required()->maxLength(150),
            TextInput::make('brand')->required()->maxLength(80)->datalist(fn () => Product::distinct()->orderBy('brand')->pluck('brand')->all()),
            TextInput::make('series')->maxLength(80),
            TextInput::make('size')->required()->maxLength(40)->helperText('Battery size, e.g. NS60.'),
            TextInput::make('selling_price')->numeric()->minValue(0)->prefix('RM')->required()->default(0)
                ->helperText('Sales uses this price on new invoices.'),
            Textarea::make('description')->columnSpanFull(),
            Toggle::make('active')->default(true)->helperText('Inactive products cannot be ordered or sold.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('sku')->label('SKU')->searchable()->sortable()->weight('semibold'),
            TextColumn::make('name')->searchable()->sortable(),
            TextColumn::make('brand')->sortable(),
            TextColumn::make('size')->sortable(),
            TextColumn::make('selling_price')->label('Price')->money('MYR', locale: 'ms_MY')->sortable()->alignEnd(),
            TextColumn::make('balances_sum_on_hand')->sum('balances', 'on_hand')->label('In stock (all locations)')->default(0)->alignEnd(),
            IconColumn::make('active')->boolean(),
        ])->filters([
            SelectFilter::make('brand')->options(fn () => Product::distinct()->orderBy('brand')->pluck('brand', 'brand')->all()),
            TernaryFilter::make('active'),
        ])->recordActions([EditAction::make()])->defaultSort('sku');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageProducts::route('/')];
    }
}
