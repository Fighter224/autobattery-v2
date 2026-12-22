<?php

namespace App\Systems\Procurement\Filament\Resources\PurchaseOrders;

use App\Filament\SendToSystem;
use App\Link\Refs;
use App\Support\Act;
use App\Systems\Procurement\Actions\PurchaseOrders;
use App\Systems\Procurement\Actions\SupplierPrices;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\PurchaseOrderLine;
use App\Systems\Procurement\Models\Receipt;
use App\Systems\Procurement\Models\Supplier;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class PurchaseOrderResource extends Resource
{
    protected static ?string $model = PurchaseOrder::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static string|\UnitEnum|null $navigationGroup = 'Buying';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'po_number';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(3)->columnSpanFull()->schema([
                Select::make('supplier_id')->label('Supplier')->required()->searchable()
                    ->options(fn () => Supplier::where('active', true)->orderBy('name')->pluck('name', 'id'))
                    // Products and costs come from this supplier's price list, so the supplier is fixed once the order is saved.
                    ->disabled(fn (string $operation) => $operation === 'edit')->live()
                    ->afterStateUpdated(fn (Get $get, Set $set) => $set('lines', collect($get('lines') ?? [])
                        ->map(fn ($line) => array_merge($line, ['product_ref' => null, 'unit_cost' => null]))->all())),
                Select::make('location_ref')->label('Deliver to')->required()->searchable()
                    ->options(fn () => Refs::options('procurement', 'location'))->helperText('Locations come from HQ.'),
                DatePicker::make('expected_at')->label('Expected delivery'),
            ]),
            Repeater::make('lines')->relationship()->columnSpanFull()->label('Products')->minItems(1)->defaultItems(1)->columns(3)
                ->schema([
                    Select::make('product_ref')->label('Product')->required()->searchable()
                        // An existing line keeps its product even if the supplier no longer lists it.
                        ->options(fn (Get $get, ?PurchaseOrderLine $record) => SupplierPrices::productOptions($get('../../supplier_id'))
                            + ($record?->product_ref ? [$record->product_ref => Refs::name('procurement', 'product', $record->product_ref)] : []))
                        ->live()->afterStateUpdated(fn (Get $get, Set $set, $state) => $set('unit_cost', SupplierPrices::costFor($get('../../supplier_id'), $state)))
                        ->distinct()->columnSpan(1),
                    TextInput::make('ordered_qty')->label('Quantity')->integer()->minValue(1)->required(),
                    // From the supplier's price list; checked again when the order is saved.
                    TextInput::make('unit_cost')->label('Unit cost')->numeric()->prefix('RM')->disabled()->dehydrated()
                        ->helperText('From the supplier\'s price list.'),
                ])->helperText(fn (Get $get) => match (true) {
                    ! $get('supplier_id') => 'Choose the supplier first. Products and costs come from its price list.',
                    SupplierPrices::productOptions($get('supplier_id')) === [] => 'This supplier has no price list yet. Add its products and costs on the Suppliers page (Products & prices).',
                    default => 'Only products on this supplier\'s price list are shown.',
                }),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            // The purchase order as it would look on paper, with a Print button.
            ViewEntry::make('document')->hiddenLabel()->columnSpanFull()->view('documents.entry-purchase-order'),
            // Goods received notes (GRN): made when Inventory receives a delivery at the location.
            RepeatableEntry::make('receipts')->label('Deliveries (received in Inventory)')->columns(5)->placeholder('Nothing received yet.')->schema([
                TextEntry::make('receipt_number')->label('GRN'),
                TextEntry::make('supplier_document')->label('Supplier document'),
                TextEntry::make('received_at')->dateTime()->helperText(fn (Receipt $record) => $record->received_by_name ? 'By '.$record->received_by_name : null),
                TextEntry::make('total_cost')->label('Good units')->money('MYR', locale: 'ms_MY'),
                TextEntry::make('defective_cost')->label('Defective units')->money('MYR', locale: 'ms_MY'),
                RepeatableEntry::make('lines')->hiddenLabel()->columnSpanFull()->columns(5)->schema([
                    TextEntry::make('product_ref')->label('Product')->formatStateUsing(fn ($state) => Refs::name('procurement', 'product', $state))->columnSpan(2),
                    TextEntry::make('good_qty')->label('Good'),
                    TextEntry::make('defective_qty')->label('Defective'),
                    TextEntry::make('defect_reason')->label('Defect')->placeholder('—'),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('po_number')->label('PO number')->searchable()->sortable()->weight('semibold'),
            TextColumn::make('supplier.name')->label('Supplier')->searchable(),
            TextColumn::make('location_ref')->label('Deliver to')->formatStateUsing(fn ($state) => Refs::name('procurement', 'location', $state)),
            TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => PurchaseOrder::STATUSES[$state])
                ->color(fn ($state) => match ($state) {
                    'draft' => 'gray', 'ordered' => 'info', 'partially_received' => 'warning', 'received' => 'success', default => 'danger'
                }),
            TextColumn::make('total')->state(fn (PurchaseOrder $r) => $r->total())->money('MYR', locale: 'ms_MY')->alignEnd(),
            TextColumn::make('expected_at')->label('Expected')->date()->sortable()->placeholder('—'),
            TextColumn::make('created_at')->label('Created')->since()->sortable()->toggleable(isToggledHiddenByDefault: true),
        ])->modifyQueryUsing(fn ($query) => $query->with(['lines', 'supplier', 'receipts.lines']))
            ->filters([
                SelectFilter::make('status')->options(PurchaseOrder::STATUSES),
                SelectFilter::make('supplier_id')->label('Supplier')->relationship('supplier', 'name'),
            ])
            ->recordActions([
                ViewAction::make(),
                ActionGroup::make([
                    EditAction::make()->visible(fn (PurchaseOrder $r) => $r->status === 'draft'),
                    Action::make('order')->label('Mark as ordered')->icon('heroicon-o-paper-airplane')->requiresConfirmation()
                        ->modalDescription('Confirm the order was sent to the supplier. Inventory at the delivery location will see it under "Deliveries to receive".')
                        ->visible(fn (PurchaseOrder $r) => $r->status === 'draft')
                        ->action(fn (PurchaseOrder $r) => Act::run(fn () => PurchaseOrders::markOrdered($r), 'Marked as ordered')),
                    Action::make('close')->label('Close (rest will not come)')->icon('heroicon-o-lock-closed')->color('warning')
                        ->visible(fn (PurchaseOrder $r) => $r->status === 'partially_received')
                        ->schema([Textarea::make('reason')->required()->maxLength(500)])
                        ->action(fn (PurchaseOrder $r, array $data) => Act::run(fn () => PurchaseOrders::close($r, $data['reason']), 'Purchase order closed')),
                    Action::make('cancel')->label('Cancel order')->icon('heroicon-o-x-circle')->color('danger')->requiresConfirmation()
                        ->visible(fn (PurchaseOrder $r) => in_array($r->status, ['draft', 'ordered'], true))
                        ->action(fn (PurchaseOrder $r) => Act::run(fn () => PurchaseOrders::cancel($r), 'Purchase order cancelled')),
                    SendToSystem::make('procurement', fn (PurchaseOrder $r) => [$r->po_number.' · '.$r->supplier?->name,
                        'purchase-orders?search='.urlencode($r->po_number), $r->location_ref]),
                ]),
            ])->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManagePurchaseOrders::route('/')];
    }
}
