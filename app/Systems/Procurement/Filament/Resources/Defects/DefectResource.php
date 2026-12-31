<?php

namespace App\Systems\Procurement\Filament\Resources\Defects;

use App\Link\Refs;
use App\Systems\Procurement\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Systems\Procurement\Models\DeliveredLine;
use App\Systems\Procurement\Models\Supplier;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** Every defective battery Inventory found in a delivery, and whether the supplier has replaced it. Fills and updates itself. */
class DefectResource extends Resource
{
    protected static ?string $model = DeliveredLine::class;

    protected static ?string $slug = 'defects';

    protected static ?string $modelLabel = 'defect';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static string|\UnitEnum|null $navigationGroup = 'Buying';

    protected static ?int $navigationSort = 3;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('received_at')->label('Received')->date()->sortable()->description(fn (DeliveredLine $r) => $r->receipt_number),
            TextColumn::make('supplier_name')->label('Supplier')->wrap(),
            TextColumn::make('product_name')->label('Battery')->weight('semibold')->wrap()->description(fn (DeliveredLine $r) => $r->sku)
                ->searchable(['product_name', 'sku', 'receipt_number', 'po_number']),
            TextColumn::make('defective_qty')->label('Defective')->alignEnd(),
            TextColumn::make('defect_reason')->label('Reason')->wrap()->placeholder('—'),
            TextColumn::make('po_number')->label('Order')
                ->url(fn (DeliveredLine $r) => PurchaseOrderResource::getUrl(parameters: ['tab' => 'all', 'search' => $r->po_number])),
            TextColumn::make('replacement')->label('Status')->badge()
                ->formatStateUsing(fn (DeliveredLine $r, string $state) => DeliveredLine::REPLACEMENT[$state]
                    .($state === 'waiting' && $r->owed < $r->defective_qty ? " ({$r->owed} of {$r->defective_qty})" : ''))
                ->color(fn (string $state) => ['waiting' => 'warning', 'replaced' => 'success'][$state] ?? 'gray'),
        ])->filters([
            SelectFilter::make('supplier_id')->label('Supplier')->options(fn () => Supplier::orderBy('name')->pluck('name', 'id')->all())->searchable(),
        ])
            ->emptyStateHeading(fn () => Refs::isOff('defect') ? 'Inventory is offline' : 'No defects here')
            ->emptyStateDescription(fn () => Refs::isOff('defect') ? 'Defects are counted in Inventory and read from there. They show again when it is on.'
                : 'Defective batteries appear here by themselves when Inventory receives a delivery.')
            // The longest waiting first; in the other tabs the newest first.
            ->defaultSort('received_at', fn ($livewire) => ($livewire->activeTab ?? null) === 'waiting' ? 'asc' : 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListDefects::route('/')];
    }
}
