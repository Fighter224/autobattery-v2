<?php

namespace App\Systems\Inventory\Filament\Resources\Transfers;

use App\Link\Refs;
use App\Support\Act;
use App\Support\Staff;
use App\Systems\Inventory\Actions\Transfers;
use App\Systems\Inventory\Models\Product;
use App\Systems\Inventory\Models\Transfer;
use App\Systems\Inventory\Models\TransferLine;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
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

class TransferResource extends Resource
{
    protected static ?string $model = Transfer::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-truck';

    protected static string|\UnitEnum|null $navigationGroup = 'Stock';

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'transfer_number';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(2)->columnSpanFull()->schema([
                Select::make('source_location_ref')->label('From')->required()->searchable()->live()
                    ->options(fn () => Refs::options('inventory', 'location')),
                Select::make('destination_location_ref')->label('To')->required()->searchable()
                    ->options(fn () => Refs::options('inventory', 'location'))->different('source_location_ref'),
            ]),
            Textarea::make('reason')->rows(2)->columnSpanFull(),
            Repeater::make('lines')->relationship()->columnSpanFull()->label('Products')->minItems(1)->defaultItems(1)->columns(3)->schema([
                Select::make('product_id')->label('Product')->required()->searchable()->distinct()->columnSpan(2)
                    ->options(fn () => Product::where('active', true)->orderBy('sku')->get()->mapWithKeys(fn ($p) => [$p->id => "$p->sku · $p->name"])),
                TextInput::make('requested_qty')->label('Quantity')->integer()->minValue(1)->required(),
            ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(4)->schema([
                TextEntry::make('transfer_number')->label('Transfer'),
                TextEntry::make('source_location_ref')->label('From')->formatStateUsing(fn ($state) => Refs::name('inventory', 'location', $state)),
                TextEntry::make('destination_location_ref')->label('To')->formatStateUsing(fn ($state) => Refs::name('inventory', 'location', $state)),
                TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => Transfer::STATUSES[$state] ?? $state),
                TextEntry::make('requested_at')->dateTime(),
                TextEntry::make('dispatched_at')->dateTime()->placeholder('—'),
                TextEntry::make('received_at')->dateTime()->placeholder('—'),
                TextEntry::make('shortage_reason')->label('Shortage')->placeholder('—'),
                TextEntry::make('reason')->columnSpanFull()->placeholder('—'),
            ]),
            RepeatableEntry::make('lines')->label('Products')->columns(5)->schema([
                TextEntry::make('product.sku')->label('Product')->columnSpan(2),
                TextEntry::make('requested_qty')->label('Requested'),
                TextEntry::make('dispatched_qty')->label('Sent'),
                TextEntry::make('received_qty')->label('Arrived'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('transfer_number')->label('Transfer')->searchable()->sortable()->weight('semibold'),
            TextColumn::make('source_location_ref')->label('From')->formatStateUsing(fn ($state) => Refs::name('inventory', 'location', $state)),
            TextColumn::make('destination_location_ref')->label('To')->formatStateUsing(fn ($state) => Refs::name('inventory', 'location', $state)),
            TextColumn::make('lines_sum_requested_qty')->sum('lines', 'requested_qty')->label('Batteries')->alignEnd(),
            TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => Transfer::STATUSES[$state] ?? $state)
                ->color(fn ($state) => match ($state) {
                    'requested' => 'gray', 'approved' => 'info', 'dispatched' => 'warning', 'received' => 'success', default => 'danger'
                }),
            TextColumn::make('requested_at')->label('Requested')->since()->sortable(),
        ])->filters([SelectFilter::make('status')->options(Transfer::STATUSES)])
            ->recordActions([
                ViewAction::make(),
                Action::make('approve')->label('Approve')->icon('heroicon-o-check')->color('info')->requiresConfirmation()
                    ->visible(fn (Transfer $r) => $r->status === 'requested' && Staff::isManager())
                    ->action(fn (Transfer $r) => Act::run(fn () => Transfers::approve($r), 'Transfer approved')),
                Action::make('dispatch')->label('Send')->icon('heroicon-o-truck')->color('warning')
                    ->visible(fn (Transfer $r) => $r->status === 'approved')
                    ->modalDescription('Stock leaves the "From" location now.')
                    ->schema(fn (Transfer $record) => self::quantityFields($record, fn (TransferLine $l) => $l->requested_qty, 'Requested'))
                    ->action(fn (Transfer $r, array $data) => Act::run(fn () => Transfers::dispatch($r, $data['quantities'] ?? [], Staff::name()), 'Transfer sent')),
                Action::make('receive')->label('Receive')->icon('heroicon-o-inbox-arrow-down')->color('success')
                    ->visible(fn (Transfer $r) => $r->status === 'dispatched')
                    ->modalDescription('Stock arrives at the "To" location now.')
                    ->schema(fn (Transfer $record) => [
                        ...self::quantityFields($record, fn (TransferLine $l) => $l->dispatched_qty, 'Sent'),
                        Textarea::make('shortage_reason')->label('If less arrived, why?')->maxLength(500),
                    ])
                    ->action(fn (Transfer $r, array $data) => Act::run(fn () => Transfers::receive($r, $data['quantities'] ?? [], Staff::name(), $data['shortage_reason'] ?? null), 'Transfer received')),
                ActionGroup::make([
                    EditAction::make()->visible(fn (Transfer $r) => $r->status === 'requested'),
                    Action::make('cancel')->label('Cancel')->icon('heroicon-o-x-circle')->color('danger')->requiresConfirmation()
                        ->visible(fn (Transfer $r) => in_array($r->status, ['requested', 'approved'], true))
                        ->action(fn (Transfer $r) => Act::run(fn () => Transfers::cancel($r), 'Transfer cancelled')),
                ]),
            ])->defaultSort('requested_at', 'desc');
    }

    private static function quantityFields(Transfer $transfer, callable $default, string $hint): array
    {
        return [Section::make('Quantities')->columns(2)->schema($transfer->lines()->with('product')->get()->map(fn (TransferLine $l) => TextInput::make("quantities.$l->id")
            ->label($l->product->sku.' · '.$l->product->name)->helperText("$hint: ".$default($l))
            ->integer()->minValue(0)->default($default($l))->required())->all())];
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageTransfers::route('/')];
    }
}
