<?php

namespace App\Systems\Inventory\Filament\Resources\Products;

use App\Support\Act;
use App\Support\Numbers;
use App\Support\Staff;
use App\Systems\Inventory\Actions\Prices;
use App\Systems\Inventory\Models\Product;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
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
            TextColumn::make('cost')->label('Cost')->state(fn (Product $r) => Prices::cost($r->id))->money('MYR', locale: 'ms_MY')->alignEnd()
                ->placeholder('Not set yet')->tooltip('From Procurement: the highest current cost among its suppliers.'),
            TextColumn::make('selling_price')->label('Selling price')->sortable()->alignEnd()->badge(fn (Product $r) => ! $r->hasPrice())
                ->formatStateUsing(fn (Product $r) => $r->hasPrice() ? Numbers::money($r->selling_price) : 'Needs price')
                ->color(fn (Product $r) => ! $r->hasPrice() ? 'warning' : ((float) $r->selling_price <= Prices::cost($r->id) ? 'danger' : null)),
            TextColumn::make('balances_sum_on_hand')->sum('balances', 'on_hand')->label('In stock (all locations)')->default(0)->alignEnd(),
            IconColumn::make('active')->boolean(),
        ])->filters([
            TernaryFilter::make('active')->placeholder('All')->trueLabel('Active')->falseLabel('Inactive'),
        ])->recordActions([self::priceAction(), EditAction::make()])->defaultSort('sku');
    }

    /** The selling price, set by a manager who sees what the battery costs. */
    private static function priceAction(): Action
    {
        return Action::make('price')->label(fn (Product $r) => $r->hasPrice() ? 'Change price' : 'Set price')->icon('heroicon-o-tag')
            ->color(fn (Product $r) => $r->hasPrice() ? 'gray' : 'success')->visible(fn () => Staff::isManager())->modalWidth('lg')
            ->modalHeading(fn (Product $r) => 'Selling price of '.$r->sku)->modalDescription(fn (Product $r) => $r->name)->modalSubmitActionLabel('Save price')
            ->fillForm(fn (Product $r) => ['selling_price' => $r->hasPrice() ? $r->selling_price : Prices::suggested(Prices::cost($r->id))])
            ->schema([
                Grid::make(2)->schema([
                    TextEntry::make('cost')->label('Cost')->weight('bold')->state(fn (Product $record) => ($cost = Prices::cost($record->id)) === null
                        ? 'Not set yet by Procurement' : Numbers::money($cost)),
                    TextEntry::make('suggested')->label('Suggested price')->weight('bold')->state(fn (Product $record) => ($price = Prices::suggested(Prices::cost($record->id))) === null
                        ? '—' : Numbers::money($price))->helperText('Cost + '.config('autobattery.markup').'%, rounded up.'),
                ]),
                TextInput::make('selling_price')->label('Selling price')->numeric()->minValue(0.01)->prefix('RM')->required()->live(debounce: 400)
                    ->helperText('Sales uses this price on new invoices.'),
                TextEntry::make('profit')->label('Profit on each')->weight('bold')
                    ->state(fn (Get $get, Product $record) => Prices::profit(Prices::cost($record->id), (float) $get('selling_price')) ?? '—')
                    ->color(fn (Get $get, Product $record) => ($cost = Prices::cost($record->id)) && (float) $get('selling_price') <= $cost ? 'danger' : 'success')
                    ->helperText(fn (Get $get, Product $record) => ($cost = Prices::cost($record->id)) && filled($get('selling_price')) && (float) $get('selling_price') <= $cost
                        ? 'Check this: the price is not above the cost.' : null),
            ])
            ->action(fn (Product $r, array $data) => Act::run(fn () => Prices::set($r, $data['selling_price']), 'Selling price saved'));
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageProducts::route('/')];
    }
}
