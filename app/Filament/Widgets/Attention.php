<?php

namespace App\Filament\Widgets;

use App\Link\Refs;
use App\Support\Numbers;
use App\Support\Staff;
use App\Systems\Accounting\Filament\Resources\SupplierBills\SupplierBillResource;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Inventory\Filament\Resources\StockBalances\StockBalanceResource;
use App\Systems\Inventory\Models\StockBalance;
use App\Systems\Procurement\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Sales\Filament\Resources\Invoices\InvoiceResource;
use App\Systems\Sales\Models\Invoice;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** The work waiting in the open system: late deliveries, low stock, unpaid invoices, bills coming due. */
class Attention extends TableWidget
{
    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        $table = match (Filament::getCurrentPanel()->getId()) {
            'procurement' => $table->heading('Waiting for delivery')
                ->description('Ordered from suppliers and not fully received yet. Late ones first.')
                ->query(PurchaseOrder::query()->with('supplier')->whereIn('status', ['ordered', 'partially_received'])->orderBy('expected_at'))
                ->columns([
                    TextColumn::make('po_number')->label('Order')->weight('bold'),
                    TextColumn::make('supplier.name')->label('Supplier'),
                    TextColumn::make('location_ref')->label('Deliver to')->formatStateUsing(fn ($state) => Refs::name('procurement', 'location', $state)),
                    TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => PurchaseOrder::STATUSES[$state]),
                    TextColumn::make('expected_at')->label('Expected')->date('d M Y')->color(fn ($state) => $state && $state->isPast() ? 'danger' : null),
                ])
                ->headerActions([Action::make('all')->label('All purchase orders')->link()->url(PurchaseOrderResource::getUrl())]),
            'inventory' => $table->heading('Below reorder level')
                ->description('Order or transfer more of these soon.')
                ->query(StockBalance::query()->with('product')->where('reorder_level', '>', 0)->whereColumn('on_hand', '<=', 'reorder_level')->orderBy('on_hand'))
                ->columns([
                    TextColumn::make('location_ref')->label('Location')->formatStateUsing(fn ($state) => Refs::name('inventory', 'location', $state)),
                    TextColumn::make('product.sku')->label('SKU')->weight('bold'),
                    TextColumn::make('product.name')->label('Battery'),
                    TextColumn::make('on_hand')->label('In stock')->numeric()->color('danger'),
                    TextColumn::make('reorder_level')->label('Reorder at')->numeric(),
                ])
                ->headerActions([Action::make('all')->label('All stock')->link()->url(StockBalanceResource::getUrl())]),
            'sales' => $table->heading('Waiting for payment')
                ->description('Issued invoices the customer has not fully paid.')
                ->query(Invoice::query()->with('customer')->when(Staff::ownBranchOnly(), fn ($q) => $q->where('location_ref', Staff::locationId() ?? '-'))->where('status', 'issued')->where('payment_status', '!=', 'paid')->orderBy('issued_at'))
                ->columns([
                    TextColumn::make('invoice_number')->label('Invoice')->weight('bold'),
                    TextColumn::make('customer.name')->label('Customer'),
                    TextColumn::make('location_ref')->label('Branch')->formatStateUsing(fn ($state) => Refs::name('sales', 'location', $state)),
                    TextColumn::make('issued_at')->label('Issued')->since(),
                    TextColumn::make('balance')->label('Still to pay')->state(fn (Invoice $r) => Numbers::money($r->balance()))->color('warning'),
                ])
                ->headerActions([Action::make('all')->label('All invoices')->link()->url(InvoiceResource::getUrl())]),
            'accounting' => $table->heading('Bills to pay in the next 14 days')
                ->description('Including bills that are already late.')
                ->query(SupplierBill::query()->whereIn('status', ['unpaid', 'partial'])->where('due_date', '<=', today()->addDays(14))->orderBy('due_date'))
                ->columns([
                    TextColumn::make('bill_number')->label('Bill')->weight('bold'),
                    TextColumn::make('supplier_ref')->label('Supplier')->formatStateUsing(fn ($state) => Refs::name('accounting', 'supplier', $state)),
                    TextColumn::make('due_date')->label('Due')->date('d M Y')->color(fn ($state) => $state->isPast() ? 'danger' : null),
                    TextColumn::make('outstanding')->label('Still to pay')->state(fn (SupplierBill $r) => Numbers::money($r->outstanding())),
                ])
                ->headerActions([Action::make('all')->label('All supplier bills')->link()->url(SupplierBillResource::getUrl())]),
        };

        return $table->paginated([5])->defaultPaginationPageOption(5)->emptyStateHeading('Nothing waiting')->emptyStateIcon('heroicon-o-check-circle');
    }

    public static function canView(): bool
    {
        return Filament::getCurrentPanel()?->getId() !== 'hq';
    }
}
