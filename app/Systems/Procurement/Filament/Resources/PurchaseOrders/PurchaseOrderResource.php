<?php

namespace App\Systems\Procurement\Filament\Resources\PurchaseOrders;

use App\Link\Refs;
use App\Support\Act;
use App\Support\Numbers;
use App\Support\Staff;
use App\Systems\Procurement\Actions\PurchaseOrders;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\PurchaseOrderLine;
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
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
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
                    ->options(fn () => Supplier::where('active', true)->orderBy('name')->pluck('name', 'id')),
                Select::make('location_ref')->label('Deliver to')->required()->searchable()
                    ->options(fn () => Refs::options('procurement', 'location'))->helperText('Locations come from HQ.'),
                DatePicker::make('expected_at')->label('Expected delivery'),
            ]),
            Repeater::make('lines')->relationship()->columnSpanFull()->label('Products')->minItems(1)->defaultItems(1)->columns(3)
                ->schema([
                    Select::make('product_ref')->label('Product')->required()->searchable()
                        ->options(fn () => Refs::options('procurement', 'product'))->distinct()->columnSpan(1),
                    TextInput::make('ordered_qty')->label('Quantity')->integer()->minValue(1)->required(),
                    TextInput::make('unit_cost')->label('Unit cost')->numeric()->minValue(0)->prefix('RM')->required(),
                ])->helperText('Products come from Inventory.'),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(4)->schema([
                TextEntry::make('po_number')->label('PO number'),
                TextEntry::make('supplier.name')->label('Supplier'),
                TextEntry::make('location_ref')->label('Deliver to')->formatStateUsing(fn ($state) => Refs::name('procurement', 'location', $state)),
                TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => PurchaseOrder::STATUSES[$state]),
                TextEntry::make('ordered_at')->dateTime()->placeholder('Not ordered yet'),
                TextEntry::make('expected_at')->date()->placeholder('—'),
                TextEntry::make('total')->state(fn (PurchaseOrder $r) => Numbers::money($r->total())),
                TextEntry::make('closed_reason')->label('Closed because')->placeholder('—'),
            ]),
            RepeatableEntry::make('lines')->label('Products')->columns(5)->schema([
                TextEntry::make('product_ref')->label('Product')->formatStateUsing(fn ($state) => Refs::name('procurement', 'product', $state))->columnSpan(2),
                TextEntry::make('ordered_qty')->label('Ordered'),
                TextEntry::make('received_qty')->label('Received'),
                TextEntry::make('unit_cost')->label('Unit cost')->money('MYR', locale: 'ms_MY'),
            ]),
            RepeatableEntry::make('receipts')->label('Deliveries')->columns(4)->placeholder('Nothing received yet.')->schema([
                TextEntry::make('receipt_number')->label('Receipt'),
                TextEntry::make('supplier_document')->label('Supplier document'),
                TextEntry::make('received_at')->dateTime(),
                TextEntry::make('total_cost')->money('MYR', locale: 'ms_MY'),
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
        ])->modifyQueryUsing(fn ($query) => $query->with(['lines', 'supplier']))
            ->filters([
                SelectFilter::make('status')->options(PurchaseOrder::STATUSES),
                SelectFilter::make('supplier_id')->label('Supplier')->relationship('supplier', 'name'),
            ])
            ->recordActions([
                ViewAction::make(),
                self::receiveAction(),
                ActionGroup::make([
                    EditAction::make()->visible(fn (PurchaseOrder $r) => $r->status === 'draft'),
                    Action::make('order')->label('Mark as ordered')->icon('heroicon-o-paper-airplane')->requiresConfirmation()
                        ->modalDescription('Confirm the order was sent to the supplier.')
                        ->visible(fn (PurchaseOrder $r) => $r->status === 'draft')
                        ->action(fn (PurchaseOrder $r) => Act::run(fn () => PurchaseOrders::markOrdered($r), 'Marked as ordered')),
                    Action::make('close')->label('Close (rest will not come)')->icon('heroicon-o-lock-closed')->color('warning')
                        ->visible(fn (PurchaseOrder $r) => $r->status === 'partially_received')
                        ->schema([Textarea::make('reason')->required()->maxLength(500)])
                        ->action(fn (PurchaseOrder $r, array $data) => Act::run(fn () => PurchaseOrders::close($r, $data['reason']), 'Purchase order closed')),
                    Action::make('cancel')->label('Cancel order')->icon('heroicon-o-x-circle')->color('danger')->requiresConfirmation()
                        ->visible(fn (PurchaseOrder $r) => in_array($r->status, ['draft', 'ordered'], true))
                        ->action(fn (PurchaseOrder $r) => Act::run(fn () => PurchaseOrders::cancel($r), 'Purchase order cancelled')),
                ]),
            ])->defaultSort('created_at', 'desc');
    }

    /** Record a delivery: Inventory adds the stock and Accounting gets the receipt to bill. */
    private static function receiveAction(): Action
    {
        return Action::make('receive')->label('Receive goods')->icon('heroicon-o-inbox-arrow-down')->color('success')
            ->visible(fn (PurchaseOrder $r) => in_array($r->status, ['ordered', 'partially_received'], true))
            ->modalDescription('Stock is added in Inventory at the delivery location, and Accounting receives this delivery to bill.')
            ->schema(fn (PurchaseOrder $record) => [
                TextInput::make('supplier_document')->label('Supplier delivery order / invoice number')->required()->maxLength(100),
                Section::make('Quantity received now')->columns(2)->schema(
                    $record->lines->filter(fn (PurchaseOrderLine $l) => $l->outstanding() > 0)->map(fn (PurchaseOrderLine $l) => TextInput::make("quantities.$l->id")
                        ->label(Refs::name('procurement', 'product', $l->product_ref))
                        ->helperText("Still to come: {$l->outstanding()}")
                        ->integer()->minValue(0)->maxValue($l->outstanding())->default($l->outstanding())->required())->values()->all()
                ),
            ])
            ->action(fn (PurchaseOrder $r, array $data) => Act::run(
                fn () => PurchaseOrders::receive($r, $data['quantities'] ?? [], $data['supplier_document'], Staff::id()),
                'Goods received. Inventory and Accounting have been told.'
            ));
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManagePurchaseOrders::route('/')];
    }
}
