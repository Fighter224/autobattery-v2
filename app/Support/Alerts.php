<?php

namespace App\Support;

use App\Link\Refs;
use App\Systems\Accounting\Actions\ReceiptsToBill;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Inventory\Actions\Prices;
use App\Systems\Inventory\Models\Product;
use App\Systems\Inventory\Models\StockBalance;
use App\Systems\Procurement\Models\Receipt;
use App\Systems\Sales\Models\Invoice;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The automatic messages in the bell. Each text carries the key details, so it is useful without opening it.
 *
 * Sent when an event arrives (the receiving system tells its own users):
 *   new battery → Procurement (to add its cost), cost set or changed → Inventory's managers (to set the selling price),
 *   purchase order ordered → Inventory, delivery received → Procurement, bills made → Accounting.
 * Checked every hour by autobattery:notify-daily, each system for its own data, at most once a day (or once):
 *   low stock (Inventory → Procurement and Sales), supplier bills due (Accounting), invoices unpaid 30+ days (Sales).
 * A message that cannot be made never stops the business change it is about.
 */
final class Alerts
{
    /** Days an unpaid invoice waits before Sales is told. */
    public const INVOICE_DAYS = 30;

    /** Bills due within this many days are listed. */
    public const BILL_DAYS = 3;

    /** Inventory, after Procurement's po.ordered event. */
    public static function poOrdered(array $p): void
    {
        self::safely(function () use ($p) {
            $units = collect($p['lines'] ?? [])->sum(fn ($l) => (int) ($l['ordered_qty'] ?? 0));
            $skus = Product::whereIn('id', collect($p['lines'] ?? [])->pluck('product_id')->all())->pluck('sku', 'id');
            $list = collect($p['lines'] ?? [])->map(fn ($l) => ($skus[strtolower($l['product_id'])] ?? $skus[$l['product_id']] ?? 'battery').' ×'.(int) $l['ordered_qty'])
                ->take(4)->implode(', ');
            $where = Refs::get('inventory', 'location', $p['location_id'] ?? null)?->name ?? 'your location';
            $expected = ! empty($p['expected_at']) ? ' Expected '.Carbon::parse($p['expected_at'])->format('j M').'.' : '';
            Notices::send('inventory', 'inventory', 'po-ordered:'.$p['po_id'], "{$p['po_number']} coming to $where, $units units",
                "From {$p['supplier_name']}: $list.$expected Receive it in Deliveries to receive.",
                Notices::deliveryLink($p['po_id'], $p['po_number']), $p['location_id'] ?? null);
        });
    }

    /** Procurement, when Inventory adds a battery: it cannot be ordered or priced until a supplier's cost is known. */
    public static function productAdded(Product $product): void
    {
        self::safely(fn () => Notices::send('inventory', 'procurement', 'product-added:'.$product->id, "New battery {$product->sku}: add its cost",
            "{$product->name} is in the product list. Choose the supplier that sells it and add what it costs.",
            ['procurement', 'battery-costs?'.http_build_query(['search' => $product->sku, 'tableAction' => 'cost', 'tableActionRecord' => $product->id])]));
    }

    /**
     * Inventory's managers, after Procurement's costs.changed event: a battery without a selling price got a cost, or a cost changed.
     * One message for all of them. A battery that has a price and gets its first cost is only mentioned when the price is not above it.
     *
     * @param  array<string, float>  $before  product id => cost
     * @param  array<string, float>  $after
     */
    public static function costsChanged(array $before, array $after): void
    {
        self::safely(function () use ($before, $after) {
            $changed = array_filter($after, fn (float $cost, string $id) => ($before[$id] ?? null) !== $cost, ARRAY_FILTER_USE_BOTH);
            if ($changed === []) {
                return;
            }
            $products = collect(array_chunk(array_keys($changed), 500))->flatMap(fn ($ids) => Product::whereIn('id', $ids)->where('active', true)->get())
                ->filter(fn (Product $p) => ! $p->hasPrice() || isset($before[$p->id]) || (float) $p->selling_price <= $changed[$p->id])->sortBy('sku')->values();
            if ($products->isEmpty()) {
                return;
            }
            $key = 'costs:'.md5(json_encode($products->mapWithKeys(fn ($p) => [$p->id => $changed[$p->id]])->all())).':'.now()->format('YmdHi');
            if ($products->count() === 1) {
                $p = $products->first();
                $cost = $changed[$p->id];
                [$title, $body] = $p->hasPrice()
                    ? [isset($before[$p->id]) ? "{$p->sku} now costs ".self::rm($cost).', was '.self::rm($before[$p->id]) : "{$p->sku} costs ".self::rm($cost),
                        'It sells for '.self::rm($p->selling_price).': '.((float) $p->selling_price > $cost ? 'profit ' : 'a loss, ').Prices::profit($cost, (float) $p->selling_price)
                        .'. Suggested price: '.self::rm(Prices::suggested($cost)).'.']
                    : ["{$p->sku} costs ".self::rm($cost).': set the selling price', 'Sales cannot sell it until it has a price. Suggested price: '.self::rm(Prices::suggested($cost)).'.'];
                Notices::send('inventory', 'inventory', $key, $title, $body, ['inventory', 'products?'.http_build_query(['search' => $p->sku,
                    'tableAction' => 'price', 'tableActionRecord' => $p->id])], null, 'managers');

                return;
            }
            $new = $products->reject(fn (Product $p) => $p->hasPrice())->count();
            Notices::send('inventory', 'inventory', $key, $new === $products->count() ? "$new batteries need a selling price" : "Costs changed for {$products->count()} batteries: check the selling prices",
                $products->take(5)->map(fn (Product $p) => "{$p->sku} costs ".self::rm($changed[$p->id]))->implode(', ').($products->count() > 5 ? ' and '.($products->count() - 5).' more' : '').'.',
                ['inventory', 'products'.($new ? '?tab=needs-price' : '')], null, 'managers');
        });
    }

    /** Procurement, after Inventory's delivery.received event (the GRN is made by then). */
    public static function deliveryReceived(array $p): void
    {
        self::safely(function () use ($p) {
            $receipt = Receipt::with('purchaseOrder.supplier')->find($p['delivery_id']);
            if ($receipt === null) {
                return;
            }
            $good = collect($p['lines'] ?? [])->sum('good_qty');
            $bad = collect($p['lines'] ?? [])->sum('defective_qty');
            $reasons = collect($p['lines'] ?? [])->pluck('defect_reason')->filter()->unique()->implode(', ');
            $none = collect($p['lines'] ?? [])->where('defective_qty', '>', 0)->filter(fn ($l) => ! ($l['will_replace'] ?? true))->sum('defective_qty');
            $supplier = $receipt->purchaseOrder?->supplier?->name ?? 'the supplier';
            $where = Refs::get('procurement', 'location', $p['location_id'] ?? null)?->name;
            Notices::send('procurement', 'procurement', 'delivery:'.$p['delivery_id'], "{$receipt->receipt_number} from $supplier: $good good, $bad defective",
                "{$p['po_number']}".($where ? " at $where" : '').", document {$p['supplier_document']}".($bad > 0 ? ". Defective: $reasons" : '')
                .($bad > $none ? '. Waiting for '.($bad - $none).' replacement'.($bad - $none === 1 ? '' : 's') : '')
                .($none > 0 ? ". No replacement for $none: order again if still needed" : '')
                .'. Received by '.($p['received_by'] ?? 'Inventory').'.',
                ['procurement', ($bad > 0 ? 'defects?tab=all&search=' : 'receipts?search=').urlencode($receipt->receipt_number)], $p['location_id'] ?? null);
        });
    }

    /** Accounting, after Procurement's receipt.posted event made the bill. */
    public static function billsMade(array $p): void
    {
        self::safely(function () use ($p) {
            $goods = SupplierBill::find(ReceiptsToBill::billId($p['receipt_id'], 'goods'));
            if ($goods === null) {
                return; // Only defective units: nothing to pay.
            }
            $defective = (int) collect($p['lines'] ?? [])->sum('defective_qty');
            $title = 'New supplier bill '.self::rm($goods->amount)." for {$p['supplier_name']}";
            $where = Refs::get('accounting', 'location', $p['location_id'] ?? null)?->name;
            $body = "{$p['receipt_number']} / {$p['po_number']}".($where ? " at $where" : '').'.'
                .' Due '.$goods->due_date->format('j M Y').'.'
                .($defective > 0 ? " $defective defective, not charged." : '');
            Notices::send('accounting', 'accounting', 'bill:'.$p['receipt_id'], $title, $body,
                ['accounting', 'supplier-bills?search='.urlencode((string) $p['supplier_document'])]);
        });
    }

    /** Accounting: a new running cost waits for a manager. */
    public static function expenseSubmitted(object $expense, ?int $userId): void
    {
        self::safely(function () use ($expense, $userId) {
            $by = Refs::get('accounting', 'staff', $userId)?->name ?? 'staff';
            $where = Refs::get('accounting', 'location', $expense->location_ref)?->name ?? 'a location';
            Notices::send('accounting', 'accounting', 'expense:'.$expense->id, 'Expense to approve: '.self::rm($expense->amount),
                ucfirst((string) $expense->category)." at $where: {$expense->description}. Submitted by $by.",
                ['accounting', 'operating-expenses?search='.urlencode(mb_substr((string) $expense->description, 0, 40))], null, 'managers');
        });
    }

    /** The hourly check of one system's own data. Returns how many messages were made or queued. */
    public static function daily(string $system): int
    {
        return match ($system) {
            'inventory' => self::lowStock(),
            'accounting' => self::billsDue(),
            'sales' => self::unpaidInvoices(),
            default => 0,
        };
    }

    /** One message per location per day, listing the batteries at or below their reorder level. */
    public static function lowStock(): int
    {
        $low = StockBalance::with('product:id,sku')->where('reorder_level', '>', 0)->get()
            ->filter(fn (StockBalance $b) => $b->on_hand <= $b->reorder_level)->groupBy('location_ref');
        $count = 0;
        foreach ($low as $location => $rows) {
            $ref = Refs::get('inventory', 'location', $location);
            $where = $ref?->name ?? 'a location';
            $rows = $rows->sortBy('on_hand')->values();
            $list = $rows->take(5)->map(fn (StockBalance $b) => ($b->product?->sku ?? 'battery')." {$b->on_hand} left")->implode(', ')
                .($rows->count() > 5 ? ' and '.($rows->count() - 5).' more' : '');
            $first = $rows->first();
            $title = $rows->count() === 1 ? ($first->product?->sku ?? 'A battery')." low at $where: {$first->on_hand} left" : "{$rows->count()} batteries low at $where";
            $link = ['inventory', 'stock'.($rows->count() === 1 ? '?search='.urlencode((string) $first->product?->sku) : '')];
            $key = 'low-stock:'.strtolower($location).':'.today()->toDateString();
            Notices::send('inventory', 'procurement', $key, $title, "At or below the reorder level: $list.", $link);
            if (($ref?->payload['location_type'] ?? 'branch') !== 'warehouse') {
                Notices::send('inventory', 'sales', $key, $title, "At or below the reorder level: $list.", $link, $location, linkOnly: 'managers'); // cashiers cannot open Inventory
            }
            $count++;
        }

        return $count;
    }

    /** One message a day listing the supplier bills due within 3 days or overdue. */
    public static function billsDue(): int
    {
        $bills = SupplierBill::whereIn('status', ['unpaid', 'partial'])->where('due_date', '<=', today()->addDays(self::BILL_DAYS)->toDateString())
            ->orderBy('due_date')->get();
        if ($bills->isEmpty()) {
            return 0;
        }
        $overdue = $bills->filter(fn (SupplierBill $b) => $b->due_date->lt(today()))->count();
        $total = $bills->sum(fn (SupplierBill $b) => $b->outstanding());
        $parts = array_filter([$overdue ? "$overdue overdue" : null, $bills->count() - $overdue ? ($bills->count() - $overdue).' due within '.self::BILL_DAYS.' days' : null]);
        $list = $bills->take(5)->map(fn (SupplierBill $b) => (Refs::get('accounting', 'supplier', $b->supplier_ref)?->name ?? 'Supplier')
            ." {$b->bill_number} ".self::rm($b->outstanding()).' ('.($b->due_date->lt(today()) ? 'was due ' : 'due ').$b->due_date->format('j M').')')->implode('; ')
            .($bills->count() > 5 ? '; and '.($bills->count() - 5).' more' : '');
        Notices::send('accounting', 'accounting', 'bills-due:'.today()->toDateString(),
            'Supplier bills to pay: '.implode(', ', $parts).', '.self::rm($total), $list.'.', ['accounting', 'supplier-bills']);

        return 1;
    }

    /** Once per invoice, when it has been unpaid for 30 days (looked for up to a week later, for computers that were off). */
    public static function unpaidInvoices(): int
    {
        $invoices = Invoice::with('customer:id,name')->where('status', 'issued')->where('payment_status', '!=', 'paid')
            ->whereBetween('issued_at', [now()->subDays(self::INVOICE_DAYS + 7), now()->subDays(self::INVOICE_DAYS)])->get();
        foreach ($invoices as $invoice) {
            $owed = round((float) $invoice->net_total - (float) $invoice->paid_total, 2);
            $where = Refs::get('sales', 'location', $invoice->location_ref)?->name;
            Notices::send('sales', 'sales', 'invoice-unpaid:'.$invoice->id, "{$invoice->invoice_number} unpaid for ".self::INVOICE_DAYS.' days',
                ($invoice->customer?->name ?? 'Customer').' still owes '.self::rm($owed).($where ? " at $where" : '')
                .'. Issued '.$invoice->issued_at->format('j M Y').'.',
                ['sales', 'invoices?search='.urlencode($invoice->invoice_number)], $invoice->location_ref);
        }

        return $invoices->count();
    }

    private static function rm(mixed $amount): string
    {
        return 'RM '.number_format((float) $amount, 2);
    }

    private static function safely(callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
