<?php

namespace App\Link;

use App\Support\Systems;
use App\Systems\Accounting\Models\OperatingExpense;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Hq\Models\Location;
use App\Systems\Inventory\Models\Delivery;
use App\Systems\Inventory\Models\DeliveryLine;
use App\Systems\Inventory\Models\Product;
use App\Systems\Inventory\Models\StockBalance;
use App\Systems\Inventory\Models\StockMovement;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\Receipt;
use App\Systems\Procurement\Models\Supplier;
use App\Systems\Sales\Models\Invoice;
use App\Systems\Sales\Models\InvoiceItem;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * Tables one system lets the others read live (POST /link/{system}/table). Nothing is saved by the reader.
 * Only the columns written here leave the system: never passwords, customer details or average costs.
 */
final class Tables
{
    /** owner => table => title */
    public const ALL = [
        'hq' => ['locations' => 'Locations'],
        'procurement' => ['purchase_orders' => 'Purchase orders', 'receipts' => 'Goods received', 'suppliers' => 'Suppliers'],
        'inventory' => ['stock' => 'Stock at every location', 'products' => 'Products and prices', 'movements' => 'Stock movements', 'delivery_lines' => 'Goods received per product'],
        'sales' => ['invoices' => 'Invoices', 'items_sold' => 'Batteries sold'],
        'accounting' => ['bills' => 'Supplier bills', 'expenses' => 'Running costs'],
    ];

    /** Which tables each system's screen offers: what its staff need for their work. HQ sees every other system. */
    private const VIEWERS = [
        'procurement' => ['inventory' => ['stock', 'products'], 'sales' => ['items_sold'], 'hq' => ['locations']],
        'inventory' => ['procurement' => ['purchase_orders'], 'sales' => ['items_sold'], 'hq' => ['locations']],
        'sales' => ['inventory' => ['stock', 'products'], 'hq' => ['locations']],
        'accounting' => ['procurement' => ['receipts', 'purchase_orders', 'suppliers'], 'inventory' => ['delivery_lines'], 'sales' => ['invoices'], 'hq' => ['locations']],
    ];

    private const PER_PAGE = 25;

    /** "owner.table" => filter => column, value => allowed values. Only these filters are applied. */
    private const FILTERS = [
        'sales.invoices' => ['status' => ['status', ['issued', 'completed', 'cancelled']]],
    ];

    /** @return array<string, string> "owner.table" => label, for the tables this system's screen offers */
    public static function offeredTo(string $viewer): array
    {
        $offered = self::VIEWERS[$viewer] ?? array_map('array_keys', array_diff_key(self::ALL, [$viewer => true]));
        $options = [];
        foreach ($offered as $owner => $tables) {
            foreach ($tables as $table) {
                $options["$owner.$table"] = Systems::label($owner).' · '.self::ALL[$owner][$table];
            }
        }

        return $options;
    }

    /** Asks the owner for one page of a table. Locations are HQ's, so this side finds the ones with a matching name. */
    public static function ask(string $owner, string $asker, array $data): array
    {
        $search = trim((string) ($data['search'] ?? ''));
        $places = $search === '' || $owner === 'hq' ? [] : Refs::all($asker, 'location')->filter(fn (Ref $l) => stripos($l->name, $search) !== false)->keys()->all();

        return Link::call($owner, 'table', $data + ['places' => $places]);
    }

    /** One page of a table, answered by the system that owns it. */
    public static function page(string $system, string $table, string $search = '', int $page = 1, array $filters = [], array $places = []): array
    {
        if (! isset(self::ALL[$system][$table])) {
            throw new InvalidArgumentException("Unknown table $system:$table");
        }
        [$query, $searchIn, $columns] = self::define($system, $table);
        foreach (self::FILTERS["$system.$table"] ?? [] as $filter => [$column, $allowed]) {
            if (in_array($filters[$filter] ?? null, $allowed, true)) {
                $query->where($column, $filters[$filter]);
            }
        }

        $search = trim(mb_substr($search, 0, 100));
        if ($search !== '') {
            $query->where(fn (Builder $q) => self::search($q, $searchIn, "%$search%", $places));
        }
        $result = $query->paginate(self::PER_PAGE, ['*'], 'page', max(1, $page));

        return [
            'columns' => array_keys($columns),
            'rows' => $result->getCollection()->map(fn ($record) => array_map(fn (callable $value) => $value($record), array_values($columns)))->all(),
            'total' => $result->total(), 'page' => $result->currentPage(), 'pages' => $result->lastPage(),
        ];
    }

    /** $in: column names, "relation.column", or "@location_column" for the locations ($places) whose name the asking system found. */
    private static function search(Builder $query, array $in, string $like, array $places): void
    {
        foreach ($in as $column) {
            if ($column[0] === '@') {
                $query->orWhereIn(substr($column, 1), $places);
            } elseif (str_contains($column, '.')) {
                $split = strrpos($column, '.');
                $query->orWhereHas(substr($column, 0, $split), fn ($q) => $q->whereLike(substr($column, $split + 1), $like));
            } else {
                $query->orWhereLike($column, $like);
            }
        }
    }

    /** @return array{0: Builder, 1: list<string>, 2: array<string, callable>} the query, where to search, and title => value */
    private static function define(string $system, string $table): array
    {
        $place = fn (?string $id) => Refs::name($system, 'location', $id);
        $money = fn ($v) => number_format((float) $v, 2);
        $words = fn (?string $v) => ucfirst(str_replace('_', ' ', (string) $v));
        $day = fn ($v) => $v?->format('d M Y');

        return match ("$system.$table") {
            'hq.locations' => [Location::query()->orderBy('code'), ['code', 'name', 'city'], [
                'Code' => fn ($r) => $r->code, 'Name' => fn ($r) => $r->name, 'Type' => fn ($r) => $words($r->location_type),
                'City' => fn ($r) => $r->city, 'Active' => fn ($r) => $r->active ? 'Yes' : 'No',
            ]],
            'procurement.purchase_orders' => [PurchaseOrder::query()->with('supplier')->withSum('lines as ordered', 'ordered_qty')
                ->withSum('lines as received', 'received_qty')->orderByDesc('po_number'), ['po_number', 'status', 'supplier.name', '@location_ref'], [
                    'PO number' => fn ($r) => $r->po_number, 'Supplier' => fn ($r) => $r->supplier->name, 'Deliver to' => fn ($r) => $place($r->location_ref),
                    'Status' => fn ($r) => PurchaseOrder::STATUSES[$r->status], 'Expected' => fn ($r) => $day($r->expected_at),
                    'Units ordered' => fn ($r) => (int) $r->ordered, 'Units received' => fn ($r) => (int) $r->received,
                ]],
            'procurement.receipts' => [Receipt::query()->with('purchaseOrder.supplier')->orderByDesc('received_at')->orderBy('id'),
                ['receipt_number', 'supplier_document', 'purchaseOrder.po_number', 'purchaseOrder.supplier.name'], [
                    'Receipt' => fn ($r) => $r->receipt_number, 'PO number' => fn ($r) => $r->purchaseOrder->po_number,
                    'Supplier' => fn ($r) => $r->purchaseOrder->supplier->name, 'Supplier document' => fn ($r) => $r->supplier_document,
                    'Delivered to' => fn ($r) => $place($r->purchaseOrder->location_ref), 'Received' => fn ($r) => $day($r->received_at),
                    'Good units (RM)' => fn ($r) => $money($r->total_cost), 'Defective units (RM)' => fn ($r) => $money($r->defective_cost),
                ]],
            'procurement.suppliers' => [Supplier::query()->orderBy('name'), ['name', 'phone'], [
                'Supplier' => fn ($r) => $r->name, 'Phone' => fn ($r) => $r->phone, 'Payment terms (days)' => fn ($r) => $r->payment_terms_days,
                'Delivery time (days)' => fn ($r) => $r->lead_time_days, 'Active' => fn ($r) => $r->active ? 'Yes' : 'No',
            ]],
            'inventory.stock' => [StockBalance::query()->with('product')->orderByDesc('on_hand')->orderBy('id'), ['product.sku', 'product.name', '@location_ref'], [
                'SKU' => fn ($r) => $r->product->sku, 'Battery' => fn ($r) => $r->product->name, 'Location' => fn ($r) => $place($r->location_ref),
                'In stock' => fn ($r) => $r->on_hand, 'Reorder at' => fn ($r) => $r->reorder_level,
                'Level' => fn ($r) => $r->reorder_level > 0 && $r->on_hand <= $r->reorder_level ? 'Low' : 'OK',
            ]],
            'inventory.products' => [Product::query()->orderBy('sku'), ['sku', 'name', 'brand', 'size'], [
                'SKU' => fn ($r) => $r->sku, 'Battery' => fn ($r) => $r->name, 'Brand' => fn ($r) => $r->brand, 'Size' => fn ($r) => $r->size,
                'Selling price (RM)' => fn ($r) => $money($r->selling_price), 'Active' => fn ($r) => $r->active ? 'Yes' : 'No',
            ]],
            'inventory.movements' => [StockMovement::query()->with('product')->orderByDesc('occurred_at')->orderBy('id'),
                ['reference_label', 'product.sku', 'product.name', '@location_ref'], [
                    'Date' => fn ($r) => $day($r->occurred_at), 'SKU' => fn ($r) => $r->product->sku, 'Location' => fn ($r) => $place($r->location_ref),
                    'Type' => fn ($r) => StockMovement::TYPES[$r->movement_type], 'Units' => fn ($r) => $r->quantity, 'Reference' => fn ($r) => $r->reference_label,
                ]],
            'inventory.delivery_lines' => [DeliveryLine::query()->with(['delivery', 'product'])
                ->orderByDesc(Delivery::select('received_at')->whereColumn('deliveries.id', 'delivery_lines.delivery_id'))->orderBy('id'),
                ['delivery.supplier_document', 'product.sku', 'product.name', 'defect_reason'], [
                    'Received' => fn ($r) => $day($r->delivery->received_at), 'Receipt' => fn ($r) => Refs::name($system, 'receipt', $r->delivery_id),
                    'Supplier document' => fn ($r) => $r->delivery->supplier_document, 'SKU' => fn ($r) => $r->product->sku, 'Battery' => fn ($r) => $r->product->name,
                    'Good' => fn ($r) => $r->good_qty, 'Defective' => fn ($r) => $r->defective_qty, 'Defect' => fn ($r) => $r->defect_reason,
                    'Replacement' => fn ($r) => $r->defective_qty > 0 ? ($r->will_replace ? 'Supplier will replace' : 'No replacement') : null, 'Unit cost (RM)' => fn ($r) => $money($r->unit_cost),
                ]],
            'sales.invoices' => [Invoice::query()->where('status', '!=', 'draft')->orderByDesc('issued_at')->orderBy('id'), ['invoice_number', 'status', '@location_ref'], [
                'Invoice' => fn ($r) => $r->invoice_number, 'Branch' => fn ($r) => $place($r->location_ref), 'Issued' => fn ($r) => $day($r->issued_at),
                'Status' => fn ($r) => Invoice::STATUSES[$r->status], 'Total (RM)' => fn ($r) => $money($r->net_total),
                'Paid (RM)' => fn ($r) => $money($r->paid_total), 'Still to pay (RM)' => fn ($r) => $r->status === 'cancelled' ? $money(0) : $money($r->balance()),
            ]],
            'sales.items_sold' => [InvoiceItem::query()->with('invoice')->whereHas('invoice', fn ($q) => $q->whereIn('status', ['issued', 'completed']))
                ->orderByDesc('created_at')->orderBy('id'), ['sku', 'description', 'invoice.invoice_number'], [
                    'Sold on' => fn ($r) => $day($r->invoice->issued_at), 'SKU' => fn ($r) => $r->sku, 'Battery' => fn ($r) => $r->description,
                    'Branch' => fn ($r) => $place($r->invoice->location_ref), 'Units' => fn ($r) => $r->quantity, 'Invoice' => fn ($r) => $r->invoice->invoice_number,
                ]],
            'accounting.bills' => [SupplierBill::query()->orderByDesc('due_date')->orderBy('id'), ['bill_number', 'status'], [
                'Bill' => fn ($r) => $r->bill_number, 'Supplier' => fn ($r) => Refs::name($system, 'supplier', $r->supplier_ref), 'Due' => fn ($r) => $day($r->due_date),
                'Status' => fn ($r) => SupplierBill::STATUSES[$r->status], 'Amount (RM)' => fn ($r) => $money($r->amount), 'Paid (RM)' => fn ($r) => $money($r->paid_amount),
            ]],
            'accounting.expenses' => [OperatingExpense::query()->orderByDesc('incurred_at')->orderBy('id'), ['description', 'category', 'status', '@location_ref'], [
                'Date' => fn ($r) => $day($r->incurred_at), 'Category' => fn ($r) => OperatingExpense::CATEGORIES[$r->category],
                'Location' => fn ($r) => $place($r->location_ref), 'Description' => fn ($r) => $r->description,
                'Status' => fn ($r) => OperatingExpense::STATUSES[$r->status], 'Amount (RM)' => fn ($r) => $money($r->amount),
            ]],
        };
    }
}
