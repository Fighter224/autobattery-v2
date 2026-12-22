<?php

namespace App\Systems\Inventory\Filament\Resources\StockBalances;

use App\Filament\SendToSystem;
use App\Link\Refs;
use App\Support\Act;
use App\Support\Staff;
use App\Systems\Inventory\Actions\StockLedger;
use App\Systems\Inventory\Models\Product;
use App\Systems\Inventory\Models\StockBalance;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class StockBalanceResource extends Resource
{
    protected static ?string $model = StockBalance::class;

    protected static ?string $slug = 'stock';

    protected static ?string $modelLabel = 'stock';

    protected static ?string $pluralModelLabel = 'stock';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cube';

    protected static string|\UnitEnum|null $navigationGroup = 'Stock';

    protected static ?int $navigationSort = 1;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('location_ref')->label('Location')->formatStateUsing(fn ($state) => Refs::name('inventory', 'location', $state))->sortable(),
            TextColumn::make('product.sku')->label('SKU')->searchable()->weight('semibold'),
            TextColumn::make('product.name')->label('Product')->searchable(),
            TextColumn::make('on_hand')->label('On hand')->sortable()->alignEnd()
                ->color(fn (StockBalance $r) => $r->on_hand < 0 ? 'danger' : ($r->reorder_level > 0 && $r->on_hand <= $r->reorder_level ? 'warning' : null)),
            TextColumn::make('reorder_level')->label('Reorder at')->alignEnd(),
            TextColumn::make('avg_cost')->label('Average cost')->money('MYR', locale: 'ms_MY')->alignEnd(),
            TextColumn::make('value')->state(fn (StockBalance $r) => max($r->on_hand, 0) * (float) $r->avg_cost)->money('MYR', locale: 'ms_MY')->alignEnd(),
            TextColumn::make('updated_at')->label('Last change')->since()->sortable(),
        ])->modifyQueryUsing(fn ($query) => $query->with('product'))
            ->filters([
                SelectFilter::make('location_ref')->label('Location')->options(fn () => Refs::options('inventory', 'location'))->searchable(),
                Filter::make('low')->label('At or below reorder level')->query(fn ($query) => $query->where('reorder_level', '>', 0)->whereColumn('on_hand', '<=', 'reorder_level')),
            ])
            ->headerActions([self::adjustAction()])
            ->recordActions([
                Action::make('adjust')->label('Adjust')->icon('heroicon-o-adjustments-horizontal')
                    ->schema([
                        TextInput::make('quantity')->label('Change (+ add, − remove)')->integer()->required()->notIn(['0']),
                        TextInput::make('reason')->required()->maxLength(120)->placeholder('e.g. Stock count, damaged battery'),
                    ])
                    ->action(fn (StockBalance $r, array $data) => Act::run(fn () => StockLedger::move($r->location_ref, $r->product_id, 'adjustment', (int) $data['quantity'], [
                        'source_ref' => (string) Str::uuid(), 'reference_label' => $data['reason'], 'recorded_by' => Staff::name(),
                    ]), 'Stock adjusted')),
                Action::make('reorder')->label('Reorder level')->icon('heroicon-o-bell-alert')->color('gray')
                    ->fillForm(fn (StockBalance $r) => ['reorder_level' => $r->reorder_level])
                    ->schema([TextInput::make('reorder_level')->integer()->minValue(0)->required()->helperText('Shown as low stock at or below this number. 0 = no alert.')])
                    ->action(fn (StockBalance $r, array $data) => $r->update(['reorder_level' => $data['reorder_level']])),
                SendToSystem::make('inventory', fn (StockBalance $r) => [$r->product?->sku.' at '.(Refs::name('inventory', 'location', $r->location_ref) ?? 'location')
                    ." ({$r->on_hand} on hand)", 'stock-balances?search='.urlencode((string) $r->product?->sku), $r->location_ref]),
            ])->defaultSort('updated_at', 'desc');
    }

    /** Add opening stock, or correct stock for a product that has none at a location yet. */
    private static function adjustAction(): Action
    {
        return Action::make('newAdjustment')->label('Adjust stock')->icon('heroicon-o-plus')
            ->schema([
                Select::make('location_ref')->label('Location')->required()->searchable()->options(fn () => Refs::options('inventory', 'location'))
                    ->default(fn () => Staff::locationId()),
                Select::make('product_id')->label('Product')->required()->searchable()
                    ->options(fn () => Product::where('active', true)->orderBy('sku')->get()->mapWithKeys(fn ($p) => [$p->id => "$p->sku · $p->name"])),
                TextInput::make('quantity')->label('Change (+ add, − remove)')->integer()->required()->notIn(['0']),
                TextInput::make('unit_cost')->label('Unit cost (for stock added)')->numeric()->minValue(0)->prefix('RM'),
                TextInput::make('reason')->required()->maxLength(120)->placeholder('e.g. Opening stock'),
            ])
            ->action(fn (array $data) => Act::run(fn () => StockLedger::move($data['location_ref'], $data['product_id'], 'adjustment', (int) $data['quantity'], array_filter([
                'unit_cost' => $data['unit_cost'] ?? null, 'source_ref' => (string) Str::uuid(), 'reference_label' => $data['reason'], 'recorded_by' => Staff::name(),
            ], fn ($v) => $v !== null && $v !== '')), 'Stock adjusted'));
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListStockBalances::route('/')];
    }
}
