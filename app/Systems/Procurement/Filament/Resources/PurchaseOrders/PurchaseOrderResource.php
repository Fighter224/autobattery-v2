<?php

namespace App\Systems\Procurement\Filament\Resources\PurchaseOrders;

use App\Filament\SendToSystem;
use App\Link\Refs;
use App\Support\Act;
use App\Support\Notices;
use App\Systems\Procurement\Actions\PurchaseOrders;
use App\Systems\Procurement\Actions\SupplierPrices;
use App\Systems\Procurement\Models\DeliveredLine;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\PurchaseOrderLine;
use App\Systems\Procurement\Models\Receipt;
use App\Systems\Procurement\Models\Supplier;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\GridDirection;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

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
                TextEntry::make('deliver_to')->label('Deliver to')->weight('semibold')
                    ->state(fn () => PurchaseOrder::warehouse()?->name ?? 'Central warehouse not received from HQ yet')
                    ->helperText('Always the central warehouse. Branches get stock by transfer.'),
                DatePicker::make('expected_at')->label('Expected delivery'),
            ]),
            Repeater::make('lines')->relationship()->columnSpanFull()->label('Products')->minItems(1)->defaultItems(1)->columns(3)
                ->schema([
                    Select::make('product_ref')->label('Product')->required()->searchable()
                        // An existing line keeps its product even if the supplier no longer lists it.
                        ->options(fn (Get $get, ?PurchaseOrderLine $record) => SupplierPrices::productOptions($get('../../supplier_id'))
                            + ($record?->product_ref ? [$record->product_ref => Refs::name('procurement', 'product', $record->product_ref)] : []))
                        ->live()->afterStateUpdated(fn (Get $get, Set $set, $state) => $set('unit_cost', SupplierPrices::costFor($get('../../supplier_id'), $state)))
                        ->disableOptionsWhenSelectedInSiblingRepeaterItems()->columnSpan(1),
                    TextInput::make('ordered_qty')->label('Quantity')->integer()->minValue(1)->required(),
                    // From the supplier's price list; checked again when the order is saved.
                    TextInput::make('unit_cost')->label('Unit cost')->numeric()->prefix('RM')->disabled()->dehydrated()
                        ->helperText('From the supplier\'s price list.'),
                ])->helperText(fn (Get $get) => match (true) {
                    ! $get('supplier_id') => 'Choose the supplier first. Products and costs come from its price list.',
                    SupplierPrices::productOptions($get('supplier_id')) === [] => 'This supplier has no price list yet. Add its products and costs on the Suppliers page (Products & prices).',
                    default => 'Only products on this supplier\'s price list are shown.',
                }),
            // Read by "New purchase order" (ManagePurchaseOrders); not a column of the order.
            Radio::make('next_step')->label('What happens next?')->columnSpanFull()->columns(['default' => 1, 'md' => 2])->gridDirection(GridDirection::Row)
                ->visibleOn('create')->dehydrated(false)->required()->live()->default('draft')
                ->options(['draft' => 'Save as draft', 'order' => 'Order now'])
                ->descriptions([
                    'draft' => self::points('Not sure yet, or not sent to the supplier.', [
                        'Inventory is not told', 'You can still edit it', 'Order it later with "Mark as ordered"',
                    ]),
                    'order' => self::points('The order is sent to the supplier.', [
                        'Inventory is told automatically', 'It appears in "Deliveries to receive"', 'It can no longer be edited, only cancelled',
                    ]),
                ])->extraAttributes(['class' => 'ab-choice']),
        ]);
    }

    /** The text of one choice card: when to pick it, then what it does. */
    private static function points(string $when, array $points): HtmlString
    {
        return new HtmlString('<strong>'.e($when).'</strong>'.collect($points)->map(fn ($p) => '<span>'.e($p).'</span>')->implode(''));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            // The purchase order as it would look on paper, with a Print button.
            ViewEntry::make('document')->hiddenLabel()->columnSpanFull()->view('documents.entry-purchase-order'),
            // Goods received notes (GRN): made when Inventory receives a delivery at the location.
            RepeatableEntry::make('receipts')->label('Deliveries (received in Inventory)')->columnSpanFull()->columns(5)->placeholder('Nothing received yet.')->schema([
                TextEntry::make('receipt_number')->label('GRN'),
                TextEntry::make('supplier_document')->label('Supplier document'),
                TextEntry::make('received_at')->label('Received')->dateTime()->helperText(fn (Receipt $record) => $record->received_by_name ? 'By '.$record->received_by_name : null),
                TextEntry::make('total_cost')->label('Good units')->money('MYR', locale: 'ms_MY'),
                TextEntry::make('defective_cost')->label('Defective units')->money('MYR', locale: 'ms_MY'),
                RepeatableEntry::make('delivered')->hiddenLabel()->columnSpanFull()->state(fn (Receipt $record) => $record->delivered())
                    ->placeholder(fn () => Refs::isOff('delivery') ? 'Inventory is offline, so the batteries cannot be shown now.' : 'No batteries listed.')->table([
                        TableColumn::make('Product')->width('46%'), TableColumn::make('Good')->alignment(Alignment::End)->width('12%'),
                        TableColumn::make('Defective')->alignment(Alignment::End)->width('14%'), TableColumn::make('Defect'),
                    ])->schema([
                        TextEntry::make('product_name')->label('Product')->weight('semibold')->helperText(fn (DeliveredLine $record) => $record->sku),
                        TextEntry::make('good_qty')->label('Good')->alignEnd(),
                        TextEntry::make('defective_qty')->label('Defective')->alignEnd()->weight(fn ($state) => $state > 0 ? 'semibold' : null)->color(fn ($state) => $state > 0 ? 'danger' : 'gray'),
                        TextEntry::make('defect_reason')->label('Defect')->placeholder('—')
                            ->helperText(fn (DeliveredLine $record) => DeliveredLine::REPLACEMENT[$record->replacement] ?? null),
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
        ])->modifyQueryUsing(fn ($query) => $query->with(['lines', 'supplier', 'receipts']))
            ->filters([
                SelectFilter::make('supplier_id')->label('Supplier')->relationship('supplier', 'name'),
            ])
            ->recordActions([
                Action::make('order')->label('Mark as ordered')->icon('heroicon-o-paper-airplane')->color('success')->requiresConfirmation()
                    ->modalDescription('Confirm the order was sent to the supplier. Inventory is told automatically and sees it under "Deliveries to receive". The order can no longer be edited, only cancelled.')
                    ->visible(fn (PurchaseOrder $r) => $r->status === 'draft')
                    ->action(fn (PurchaseOrder $r) => Act::run(fn () => PurchaseOrders::markOrdered($r), 'Marked as ordered')),
                ViewAction::make(),
                ActionGroup::make([
                    EditAction::make()->visible(fn (PurchaseOrder $r) => $r->status === 'draft'),
                    Action::make('close')->label('Close (rest will not come)')->icon('heroicon-o-lock-closed')->color('warning')
                        ->visible(fn (PurchaseOrder $r) => $r->status === 'partially_received')
                        ->schema([Textarea::make('reason')->required()->maxLength(500)])
                        ->action(fn (PurchaseOrder $r, array $data) => Act::run(fn () => PurchaseOrders::close($r, $data['reason']), 'Purchase order closed')),
                    Action::make('cancel')->label('Cancel order')->icon('heroicon-o-x-circle')->color('danger')->requiresConfirmation()
                        ->visible(fn (PurchaseOrder $r) => in_array($r->status, ['draft', 'ordered'], true))
                        ->action(fn (PurchaseOrder $r) => Act::run(fn () => PurchaseOrders::cancel($r), 'Purchase order cancelled')),
                    SendToSystem::make('procurement', fn (PurchaseOrder $r) => [$r->po_number.' · '.$r->supplier?->name,
                        'purchase-orders?search='.urlencode($r->po_number), $r->location_ref],
                        // Inventory opens its own delivery; an order that was never placed is not there.
                        ['inventory' => fn (PurchaseOrder $r) => $r->ordered_at ? Notices::deliveryLink($r->id, $r->po_number) : null]),
                ]),
            ])->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManagePurchaseOrders::route('/')];
    }
}
