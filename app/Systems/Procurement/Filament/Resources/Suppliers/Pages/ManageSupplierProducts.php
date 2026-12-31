<?php

namespace App\Systems\Procurement\Filament\Resources\Suppliers\Pages;

use App\Filament\ListTabs;
use App\Link\Refs;
use App\Support\Staff;
use App\Systems\Procurement\Actions\SupplierPrices;
use App\Systems\Procurement\Filament\Resources\Suppliers\SupplierResource;
use App\Systems\Procurement\Models\SupplierProduct;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;

/** The supplier's price list: batteries it sells and what each costs. Purchase orders take their cost from here. */
class ManageSupplierProducts extends ManageRelatedRecords
{
    use ListTabs;

    protected static string $resource = SupplierResource::class;

    protected static string $relationship = 'products';

    protected static ?string $breadcrumb = 'Products & prices';

    public function getTitle(): string|Htmlable
    {
        return 'Products & prices · '.$this->getOwnerRecord()->name;
    }

    public function getSubheading(): ?string
    {
        return 'Purchase orders to this supplier can only use these products, at these costs. Products come from Inventory, which gets the cost from here to set the selling price.'
            .(Staff::isManager() ? '' : ' Only managers and admins can change prices.');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('product_ref')->label('Product')->required()->searchable()
                ->options(fn (?SupplierProduct $record) => $record
                    ? [$record->product_ref => Refs::name('procurement', 'product', $record->product_ref)]
                    : array_diff_key(Refs::options('procurement', 'product'), array_flip($this->getOwnerRecord()->products()->pluck('product_ref')->all())))
                ->disabled(fn (?SupplierProduct $record) => $record !== null)->live(),
            TextInput::make('unit_cost')->label('Cost from this supplier')->numeric()->minValue(0)->prefix('RM')->required()->live(onBlur: true)
                ->hint(fn (Get $get, $state) => SupplierPrices::warning($get('product_ref'), $state))->hintColor('warning')
                ->helperText(fn (Get $get) => ($p = Refs::get('procurement', 'product', $get('product_ref'))) && (float) ($p->payload['selling_price'] ?? 0) > 0
                    ? 'Selling price: RM '.number_format((float) $p->payload['selling_price'], 2) : null),
            Toggle::make('active')->label('Can be ordered')->default(true),
        ])->columns(1);
    }

    public function table(Table $table): Table
    {
        $selling = fn (SupplierProduct $r) => Refs::get('procurement', 'product', $r->product_ref)?->payload['selling_price'] ?? null;

        return $table->columns([
            TextColumn::make('product_ref')->label('Product')->formatStateUsing(fn ($state) => Refs::name('procurement', 'product', $state))->weight('semibold'),
            TextColumn::make('unit_cost')->label('Cost')->money('MYR', locale: 'ms_MY')->sortable()->alignEnd()
                ->color(fn (SupplierProduct $r) => SupplierPrices::warning($r->product_ref, $r->unit_cost) ? 'warning' : null)
                ->tooltip(fn (SupplierProduct $r) => SupplierPrices::warning($r->product_ref, $r->unit_cost)),
            TextColumn::make('selling_price')->label('Selling price')->state(fn (SupplierProduct $r) => (float) $selling($r) ?: null)->money('MYR', locale: 'ms_MY')->alignEnd()->placeholder('Not set yet'),
            TextColumn::make('price_changed_at')->label('Cost set')->since()->sortable()->placeholder('—'),
            IconColumn::make('active')->label('Can be ordered')->boolean(),
        ])->headerActions([
            CreateAction::make()->label('Add product')->modalHeading('Add a product to the price list')->visible(fn () => Staff::isManager())
                ->using(fn (array $data) => $this->save($data['product_ref'], $data))->successNotification(null),
        ])
            ->recordActions([
                EditAction::make()->label('Change')->modalHeading('Change cost')->visible(fn () => Staff::isManager())
                    ->using(fn (SupplierProduct $record, array $data) => $this->save($record->product_ref, $data))->successNotification(null),
            ])
            ->emptyStateHeading('No products yet')
            ->emptyStateDescription('Add the batteries this supplier sells and their cost. Purchase orders need this list.')
            ->defaultSort('price_changed_at', 'desc');
    }

    private function save(string $productRef, array $data): SupplierProduct
    {
        // What the business pays is set by managers and admins only; storekeepers see the list.
        abort_unless(Staff::isManager(), 403, 'Only managers and admins can change prices.');
        $price = SupplierPrices::set($this->getOwnerRecord(), $productRef, $data['unit_cost'], (bool) ($data['active'] ?? true));
        $warning = SupplierPrices::warning($productRef, $price->unit_cost);
        Notification::make()->title('Price list saved')->body($warning)->{$warning ? 'warning' : 'success'}()->send();

        return $price;
    }

    protected function tabChoices(): array
    {
        return self::activeChoices('Can be ordered', 'Cannot be ordered');
    }

    protected function tabRecords(): Builder
    {
        return $this->getOwnerRecord()->products()->getQuery();
    }
}
