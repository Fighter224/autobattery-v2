<?php

namespace App\Systems\Procurement\Filament\Resources\BatteryCosts;

use App\Link\Refs;
use App\Support\Act;
use App\Support\Staff;
use App\Systems\Procurement\Actions\SupplierPrices;
use App\Systems\Procurement\Models\Battery;
use App\Systems\Procurement\Models\Supplier;
use App\Systems\Procurement\Models\SupplierProduct;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Every battery with each supplier's cost under it. The same prices as a supplier's Products & prices page, by battery. */
class BatteryCostResource extends Resource
{
    protected static ?string $model = Battery::class;

    protected static ?string $slug = 'battery-costs';

    protected static ?string $modelLabel = 'battery cost';

    protected static ?string $navigationLabel = 'Battery costs';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-tag';

    protected static string|\UnitEnum|null $navigationGroup = 'Suppliers';

    protected static ?int $navigationSort = 4;

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('code')->label('Battery')->searchable(['code', 'name'])->sortable()->weight('semibold')->description(fn (Battery $r) => $r->name)->wrap(),
            ViewColumn::make('prices')->label('Suppliers and their cost')->view('filament.supplier-costs'),
            TextColumn::make('selling_price')->label('Selling price')->state(fn (Battery $r) => (float) ($r->payload['selling_price'] ?? 0) ?: null)
                ->money('MYR', locale: 'ms_MY')->alignEnd()->placeholder('Not set yet'),
        ])->modifyQueryUsing(fn (Builder $query) => $query->with('prices.supplier'))
            ->filters([
                SelectFilter::make('supplier')->options(fn () => Supplier::orderBy('name')->pluck('name', 'id')->all())->searchable()
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null,
                        fn (Builder $q, $id) => $q->soldBy($id))),
            ])
            ->recordActions([self::costAction()])
            ->emptyStateHeading(fn () => Refs::isOff('product') ? 'Inventory is offline' : 'No batteries here')
            ->emptyStateDescription(fn () => Refs::isOff('product') ? 'The battery list belongs to Inventory. It shows here again when Inventory is on.' : 'Batteries are added in Inventory and appear here straight away.')
            ->defaultSort('code');
    }

    /** Adds a supplier's cost to a battery. With the argument "price" (the Change button of one supplier) it changes that one. */
    private static function costAction(): Action
    {
        $price = fn (Battery $battery, array $arguments): ?SupplierProduct => isset($arguments['price']) ? $battery->prices()->findOrFail($arguments['price']) : null;

        return Action::make('cost')->label('Add supplier')->icon('heroicon-o-plus')->visible(fn () => Staff::isManager())->modalWidth('lg')
            ->modalHeading(fn (Battery $record, array $arguments) => $record->code.': '.(($p = $price($record, $arguments)) ? 'cost from '.$p->supplier->name : 'add a supplier and its cost'))
            ->modalDescription(fn (Battery $record) => $record->name)->modalSubmitActionLabel('Save cost')
            ->fillForm(fn (Battery $record, array $arguments) => ($p = $price($record, $arguments)) ? ['unit_cost' => $p->unit_cost, 'active' => $p->active] : ['active' => true])
            ->schema(fn (Battery $record, array $arguments) => [
                Select::make('supplier_id')->label('Supplier')->required()->searchable()->visible(! isset($arguments['price']))
                    ->options(fn () => Supplier::where('active', true)->whereNotIn('id', $record->prices()->pluck('supplier_id'))->orderBy('name')->pluck('name', 'id')->all())
                    ->helperText('Suppliers already listed for this battery are changed with Change.'),
                TextInput::make('unit_cost')->label('Cost from this supplier')->numeric()->minValue(0)->prefix('RM')->required()->live(onBlur: true)
                    ->hint(fn ($state) => SupplierPrices::warning($record->id, $state))->hintColor('warning')
                    ->helperText('Used on new purchase orders to this supplier. Orders already made keep their cost.'),
                Toggle::make('active')->label('Can be ordered from this supplier'),
            ])
            ->action(fn (Battery $record, array $data, array $arguments) => Act::run(function () use ($record, $data, $arguments, $price) {
                abort_unless(Staff::isManager(), 403, 'Only managers and admins can change prices.');
                $supplier = $price($record, $arguments)?->supplier ?? Supplier::findOrFail($data['supplier_id']);
                SupplierPrices::set($supplier, $record->id, $data['unit_cost'], (bool) $data['active']);
            }, 'Cost saved. Inventory is told.'));
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListBatteryCosts::route('/')];
    }
}
