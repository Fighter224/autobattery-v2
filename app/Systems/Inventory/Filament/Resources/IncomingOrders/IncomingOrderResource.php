<?php

namespace App\Systems\Inventory\Filament\Resources\IncomingOrders;

use App\Link\Refs;
use App\Support\Act;
use App\Support\Staff;
use App\Systems\Inventory\Actions\Deliveries;
use App\Systems\Inventory\Models\DeliveryLine;
use App\Systems\Inventory\Models\IncomingOrder;
use App\Systems\Inventory\Models\IncomingOrderLine;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Deliveries to receive: purchase orders from Procurement, received at their location. */
class IncomingOrderResource extends Resource
{
    private const OTHER = 'other';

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
        return $schema->columns(1)->components([
            Section::make()->columns(4)->schema([
                TextEntry::make('po_number')->label('PO number'),
                TextEntry::make('supplier_name')->label('Supplier'),
                TextEntry::make('location_ref')->label('Deliver to')->formatStateUsing(fn ($state) => Refs::name('inventory', 'location', $state)),
                TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => IncomingOrder::STATUSES[$state] ?? $state),
                TextEntry::make('ordered_at')->label('Ordered')->dateTime()->placeholder('—'),
                TextEntry::make('expected_at')->label('Expected')->date()->placeholder('—'),
            ]),
            RepeatableEntry::make('lines')->label('Products')->table([
                TableColumn::make('Product')->width('46%'), TableColumn::make('Ordered')->alignment(Alignment::End),
                TableColumn::make('Received (good)')->alignment(Alignment::End), TableColumn::make('Still to come')->alignment(Alignment::End),
            ])->schema([
                TextEntry::make('product.name')->label('Product')->weight('semibold')->helperText(fn (IncomingOrderLine $record) => $record->product->sku),
                TextEntry::make('ordered_qty')->label('Ordered')->alignEnd(),
                TextEntry::make('received_qty')->label('Received (good)')->alignEnd(),
                TextEntry::make('outstanding')->label('Still to come')->alignEnd()->weight('semibold')->state(fn (IncomingOrderLine $r) => $r->outstanding()),
            ]),
            RepeatableEntry::make('deliveries')->label('Received so far')->columns(3)->placeholder('Nothing received yet.')->schema([
                TextEntry::make('supplier_document')->label('Supplier document'),
                TextEntry::make('received_at')->label('Received')->dateTime(),
                TextEntry::make('received_by')->label('By')->placeholder('—'),
                RepeatableEntry::make('lines')->hiddenLabel()->columnSpanFull()->table([
                    TableColumn::make('Product')->width('46%'), TableColumn::make('Good')->alignment(Alignment::End)->width('12%'),
                    TableColumn::make('Defective')->alignment(Alignment::End)->width('14%'), TableColumn::make('Defect'),
                ])->schema([
                    TextEntry::make('product.name')->label('Product')->weight('semibold')->helperText(fn (DeliveryLine $record) => $record->product->sku),
                    TextEntry::make('good_qty')->label('Good')->alignEnd(),
                    TextEntry::make('defective_qty')->label('Defective')->alignEnd()->weight(fn ($state) => $state > 0 ? 'semibold' : null)->color(fn ($state) => $state > 0 ? 'danger' : 'gray'),
                    TextEntry::make('defect_reason')->label('Defect')->placeholder('—')
                        ->helperText(fn (DeliveryLine $record) => $record->will_replace ? null : 'No replacement'),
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
                SelectFilter::make('location_ref')->label('Location')->options(fn () => Refs::options('inventory', 'location'))->searchable()
                    ->visible(fn () => ! Staff::ownBranchOnly()),
            ])
            ->recordActions([
                ViewAction::make()->modalWidth('4xl'),
                self::receiveAction(),
            ])
            ->emptyStateHeading(fn () => Refs::isOff('order') ? 'Procurement is offline' : 'Nothing here')
            ->emptyStateDescription(fn () => Refs::isOff('order') ? 'Orders are read from Procurement. Deliveries can be received when it is on.' : 'Orders appear here when Procurement places them.')
            ->defaultSort('expected_at');
    }

    /** The storekeeper counts what arrived and how many of those are defective; the good units are worked out. */
    private static function receiveAction(): Action
    {
        return Action::make('receive')->label('Receive')->icon('heroicon-o-inbox-arrow-down')->color('success')
            ->visible(fn (IncomingOrder $r) => $r->status === 'open')->modalWidth('4xl')
            ->modalDescription('Count what arrived. Good units go into stock now. Defective units do not: they go back to the supplier.')
            ->schema(fn (IncomingOrder $record) => [
                TextInput::make('supplier_document')->label('Supplier delivery order / invoice number')->required()->maxLength(50)->live(debounce: 400)
                    ->default(fn () => $record->nextDocument())
                    ->helperText('Filled in for you. The supplier bill gets this number, so change it if the supplier\'s paper has its own.'),
                ...self::linesToCome($record)->map(fn (IncomingOrderLine $l) => Section::make($l->product->sku.' · '.$l->product->name)
                    ->description("Still to come: {$l->outstanding()}")->compact()->schema([
                        Grid::make(4)->schema([
                            TextInput::make("lines.$l->id.arrived")->label('Arrived')->integer()->minValue(0)->maxValue($l->outstanding())->default($l->outstanding())
                                ->required()->live(debounce: 400),
                            TextInput::make("lines.$l->id.defective")->label('Defective')->integer()->minValue(0)->maxValue(fn (Get $get) => (int) $get("lines.$l->id.arrived"))
                                ->default(0)->required()->live(debounce: 400)->validationMessages(['max' => 'Cannot be more than arrived.']),
                            TextEntry::make("good_$l->id")->label('Good, into stock')->size('lg')->weight('bold')
                                ->state(fn (Get $get) => self::good((array) $get("lines.$l->id"))),
                            Select::make("lines.$l->id.reason")->label('Defect reason')->native(false)->live()
                                ->options(array_combine(Deliveries::DEFECT_REASONS, Deliveries::DEFECT_REASONS) + [self::OTHER => 'Other…'])
                                ->visible(fn (Get $get) => (int) $get("lines.$l->id.defective") > 0)->required(),
                            Select::make("lines.$l->id.replacement")->label('Will the supplier replace it?')->native(false)->selectablePlaceholder(false)->live()
                                ->options(['yes' => 'Supplier will replace', 'no' => 'No replacement'])->default('yes')->required()->columnSpan(2)
                                ->visible(fn (Get $get) => (int) $get("lines.$l->id.defective") > 0)
                                ->helperText(fn (?string $state) => $state === 'no' ? 'Not waited for. If still needed, Procurement orders again.' : 'The order stays open until the replacement arrives.'),
                            TextInput::make("lines.$l->id.other_reason")->label('What is wrong with it?')->maxLength(255)->live(debounce: 400)->columnSpanFull()
                                ->visible(fn (Get $get) => (int) $get("lines.$l->id.defective") > 0 && $get("lines.$l->id.reason") === self::OTHER)->required(),
                        ]),
                    ]))->values()->all(),
                TextEntry::make('problem')->hiddenLabel()->color('danger')->state(fn (Get $get) => self::problem($record, ['supplier_document' => $get('supplier_document'), 'lines' => $get('lines')]))
                    ->visible(fn (Get $get) => self::problem($record, ['supplier_document' => $get('supplier_document'), 'lines' => $get('lines')]) !== null),
            ])
            ->modalSubmitActionLabel('Receive delivery')
            // Cannot be pressed until the numbers are right; the reason is shown above it.
            ->modalSubmitAction(fn (Action $action, IncomingOrder $record, $livewire) => $action
                ->disabled(fn () => self::problem($record, (array) (last($livewire->mountedActions ?? [])['data'] ?? [])) !== null))
            ->action(fn (IncomingOrder $r, array $data) => Act::run(
                fn () => Deliveries::receive($r, (string) $data['supplier_document'],
                    array_map(fn (array $l) => ['good' => (int) $l['arrived'] - (int) $l['defective'], 'reason' => self::reason($l), 'replace' => ($l['replacement'] ?? 'yes') !== 'no'] + $l, $data['lines'] ?? []), Staff::name()),
                'Delivery received. Good units are in stock and Procurement has been told.'
            ));
    }

    /** @return Collection<int, IncomingOrderLine> */
    private static function linesToCome(IncomingOrder $order): Collection
    {
        return $order->loadMissing('lines.product')->lines->filter(fn (IncomingOrderLine $l) => $l->outstanding() > 0);
    }

    /** The reason chosen, or the one typed for "Other". */
    private static function reason(array $line): ?string
    {
        return ($line['reason'] ?? null) === self::OTHER ? ($line['other_reason'] ?? null) : ($line['reason'] ?? null);
    }

    private static function good(array $line): int
    {
        return max(0, (int) ($line['arrived'] ?? 0) - (int) ($line['defective'] ?? 0));
    }

    /** Why the delivery cannot be received yet, in the order the form is filled in. Null when it can. */
    private static function problem(IncomingOrder $order, array $data): ?string
    {
        $arrivedInAll = 0;
        foreach (self::linesToCome($order) as $l) {
            $line = (array) ($data['lines'][$l->id] ?? []);
            [$arrived, $defective, $sku] = [$line['arrived'] ?? null, $line['defective'] ?? null, $l->product->sku];
            $problem = match (true) {
                ! is_numeric($arrived) || ! is_numeric($defective) || $arrived < 0 || $defective < 0 => 'enter how many arrived and how many are defective (0 if none).',
                $arrived > $l->outstanding() => "only {$l->outstanding()} still to come.",
                $defective > $arrived => "$defective defective is more than the $arrived that arrived.",
                $defective > 0 && blank(self::reason($line)) => 'give the defect reason.',
                default => null,
            };
            if ($problem !== null) {
                return "$sku: $problem";
            }
            $arrivedInAll += (int) $arrived;
        }

        return match (true) {
            $arrivedInAll === 0 => 'Enter at least one unit that arrived.',
            blank($data['supplier_document'] ?? null) => 'Enter the supplier delivery order or invoice number.',
            default => null,
        };
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageIncomingOrders::route('/')];
    }
}
