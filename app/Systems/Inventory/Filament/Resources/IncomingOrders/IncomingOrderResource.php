<?php

namespace App\Systems\Inventory\Filament\Resources\IncomingOrders;

use App\Link\Refs;
use App\Support\Act;
use App\Support\Staff;
use App\Systems\Inventory\Actions\Deliveries;
use App\Systems\Inventory\Models\IncomingOrder;
use App\Systems\Inventory\Models\IncomingOrderLine;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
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
use Illuminate\Database\Eloquent\Builder;

/** Deliveries to receive: purchase orders from Procurement, received at their location. */
class IncomingOrderResource extends Resource
{
    protected static ?string $model = IncomingOrder::class;

    protected static ?string $slug = 'deliveries';

    protected static ?string $modelLabel = 'delivery to receive';

    protected static ?string $pluralModelLabel = 'deliveries to receive';

    protected static ?string $navigationLabel = 'Deliveries to receive';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static string|\UnitEnum|null $navigationGroup = 'Stock';

    protected static ?int $navigationSort = 5;

    protected static ?string $recordTitleAttribute = 'po_number';

    public static function canCreate(): bool
    {
        return false;
    }

    /** Storekeepers see the deliveries for their own location; managers see every location. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->when(Staff::ownBranchOnly(), fn (Builder $q) => $q->where('location_ref', Staff::locationId() ?? '-'));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(4)->schema([
                TextEntry::make('po_number')->label('PO number'),
                TextEntry::make('supplier_name')->label('Supplier'),
                TextEntry::make('location_ref')->label('Deliver to')->formatStateUsing(fn ($state) => Refs::name('inventory', 'location', $state)),
                TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => IncomingOrder::STATUSES[$state] ?? $state),
                TextEntry::make('ordered_at')->label('Ordered')->dateTime()->placeholder('—'),
                TextEntry::make('expected_at')->label('Expected')->date()->placeholder('—'),
            ]),
            RepeatableEntry::make('lines')->label('Products')->columns(5)->schema([
                TextEntry::make('product.sku')->label('Product')->formatStateUsing(fn ($state, IncomingOrderLine $record) => "$state · {$record->product->name}")->columnSpan(2),
                TextEntry::make('ordered_qty')->label('Ordered'),
                TextEntry::make('received_qty')->label('Received (good)'),
                TextEntry::make('outstanding')->label('Still to come')->state(fn (IncomingOrderLine $r) => $r->outstanding()),
            ]),
            RepeatableEntry::make('deliveries')->label('Received so far')->columns(3)->placeholder('Nothing received yet.')->schema([
                TextEntry::make('supplier_document')->label('Supplier document'),
                TextEntry::make('received_at')->label('Received')->dateTime(),
                TextEntry::make('received_by')->label('By')->placeholder('—'),
                RepeatableEntry::make('lines')->hiddenLabel()->columnSpanFull()->columns(5)->schema([
                    TextEntry::make('product.sku')->label('Product')->columnSpan(2),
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
            TextColumn::make('supplier_name')->label('Supplier')->searchable(),
            TextColumn::make('location_ref')->label('Deliver to')->formatStateUsing(fn ($state) => Refs::name('inventory', 'location', $state)),
            TextColumn::make('outstanding')->label('Units to come')->state(fn (IncomingOrder $r) => $r->outstanding())->alignEnd(),
            TextColumn::make('expected_at')->label('Expected')->date()->sortable()->placeholder('—')
                ->color(fn (IncomingOrder $r) => $r->status === 'open' && $r->expected_at?->isPast() ? 'danger' : null),
            TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => IncomingOrder::STATUSES[$state] ?? $state)
                ->color(fn ($state) => match ($state) {
                    'open' => 'warning', 'received' => 'success', default => 'gray'
                }),
        ])->modifyQueryUsing(fn ($query) => $query->with(['lines.product', 'deliveries.lines.product']))
            ->filters([
                SelectFilter::make('status')->options(IncomingOrder::STATUSES)->default('open'),
                SelectFilter::make('location_ref')->label('Location')->options(fn () => Refs::options('inventory', 'location'))->searchable()
                    ->visible(fn () => ! Staff::ownBranchOnly()),
            ])
            ->recordActions([
                ViewAction::make()->modalWidth('4xl'),
                self::receiveAction(),
            ])->defaultSort('expected_at');
    }

    private static function receiveAction(): Action
    {
        return Action::make('receive')->label('Receive')->icon('heroicon-o-inbox-arrow-down')->color('success')
            ->visible(fn (IncomingOrder $r) => $r->status === 'open')->modalWidth('4xl')
            ->modalDescription('Count what arrived. Good units go into stock now. Defective units do not: they go back to the supplier, who still owes them.')
            ->schema(fn (IncomingOrder $record) => [
                TextInput::make('supplier_document')->label('Supplier delivery order / invoice number')->required()->maxLength(50),
                ...$record->lines()->with('product')->get()->filter(fn (IncomingOrderLine $l) => $l->outstanding() > 0)->map(fn (IncomingOrderLine $l) => Section::make($l->product->sku.' · '.$l->product->name)
                    ->description("Still to come: {$l->outstanding()}")->compact()->schema([
                        Grid::make(3)->schema([
                            TextInput::make("lines.$l->id.good")->label('Good units')->integer()->minValue(0)->maxValue($l->outstanding())->default($l->outstanding())->required(),
                            TextInput::make("lines.$l->id.defective")->label('Defective units')->integer()->minValue(0)->maxValue($l->outstanding())->default(0)->required(),
                            TextInput::make("lines.$l->id.reason")->label('Defect reason')->maxLength(255)->datalist(Deliveries::DEFECT_REASONS)
                                ->helperText('Needed if any unit is defective.'),
                        ]),
                    ]))->values()->all(),
            ])
            ->action(fn (IncomingOrder $r, array $data) => Act::run(
                fn () => Deliveries::receive($r, (string) $data['supplier_document'], $data['lines'] ?? [], Staff::name()),
                'Delivery received. Good units are in stock and Procurement has been told.'
            ));
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageIncomingOrders::route('/')];
    }
}
