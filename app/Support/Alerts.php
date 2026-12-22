<?php

namespace App\Support;

use App\Link\Refs;
use App\Models\Logins\AccountingUser;
use App\Systems\Accounting\Actions\ReceiptsToBill;
use App\Systems\Accounting\Models\SupplierBill;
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
            $units = collect($p['lines'] ?? [])->sum(fn ($l) => (int) ($l['outstanding_qty'] ?? $l['ordered_qty'] ?? 0));
            $skus = Product::whereIn('id', collect($p['lines'] ?? [])->pluck('product_id')->all())->pluck('sku', 'id');
            $list = collect($p['lines'] ?? [])->map(fn ($l) => ($skus[strtolower($l['product_id'])] ?? $skus[$l['product_id']] ?? 'battery').' ×'.(int) ($l['outstanding_qty'] ?? $l['ordered_qty']))
                ->take(4)->implode(', ');
            $where = Refs::name('inventory', 'location', $p['location_id'] ?? null) ?? 'your location';
            $expected = ! empty($p['expected_at']) ? ' Expected '.Carbon::parse($p['expected_at'])->format('j M').'.' : '';
            Notices::send('inventory', 'inventory', 'po-ordered:'.$p['po_id'], "{$p['po_number']} coming to $where, $units units",
                "From {$p['supplier_name']}: $list.$expected Receive it in Deliveries to receive.",
                ['inventory', 'incoming-orders?search='.urlencode($p['po_number'])], $p['location_id'] ?? null);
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
            $supplier = $receipt->purchaseOrder?->supplier?->name ?? 'the supplier';
            $where = Refs::name('procurement', 'location', $p['location_id'] ?? null);
            Notices::send('procurement', 'procurement', 'delivery:'.$p['delivery_id'], "{$receipt->receipt_number} from $supplier: $good good, $bad defective",
                "{$p['po_number']}".($where ? " at $where" : '').", document {$p['supplier_document']}".($bad > 0 ? ". Defective: $reasons" : '')
                .'. Received by '.($p['received_by'] ?? 'Inventory').'.',
                ['procurement', 'receipts?search='.urlencode($receipt->receipt_number)], $p['location_id'] ?? null);
        });
    }

    /** Accounting, after Procurement's receipt.posted event made the bills. */
    public static function billsMade(array $p): void
    {
        self::safely(function () use ($p) {
            $goods = SupplierBill::find(ReceiptsToBill::billId($p['receipt_id'], 'goods'));
            $defects = SupplierBill::find(ReceiptsToBill::billId($p['receipt_id'], 'defects'));
            if ($goods === null && $defects === null) {
                return;
            }
            $title = $goods ? 'New supplier bill '.self::rm($goods->amount)." for {$p['supplier_name']}" : "Defect record for {$p['supplier_name']}";
            $body = "{$p['receipt_number']} / {$p['po_number']}".(! empty($p['location_name']) ? " at {$p['location_name']}" : '').'.'
                .($goods ? ' Due '.$goods->due_date->format('j M Y').'.' : '')
                .($defects ? ' With defect record '.self::rm($defects->amount).' (not to pay).' : '');
            Notices::send('accounting', 'accounting', 'bill:'.$p['receipt_id'], $title, $body,
                ['accounting', 'supplier-bills?search='.urlencode((string) $p['supplier_document'])]);
        });
    }

    /** Accounting: a new running cost waits for a manager. */
    public static function expenseSubmitted(object $expense, ?int $userId): void
    {
        self::safely(function () use ($expense, $userId) {
            $by = ($userId ? AccountingUser::whereKey($userId)->value('name') : null) ?? 'staff';
            $where = Refs::name('accounting', 'location', $expense->location_ref) ?? 'a location';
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
            $link = ['inventory', 'stock-balances'.($rows->count() === 1 ? '?search='.urlencode((string) $first->product?->sku) : '')];
            $key = 'low-stock:'.strtolower($location).':'.today()->toDateString();
            Notices::send('inventory', 'procurement', $key, $title, "At or below the reorder level: $list.", $link);
            if (($ref?->payload['location_type'] ?? 'branch') !== 'warehouse') {
                Notices::send('inventory', 'sales', $key, $title, "At or below the reorder level: $list.", $link, $location);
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
        $list = $bills->take(5)->map(fn (SupplierBill $b) => (Refs::name('accounting', 'supplier', $b->supplier_ref) ?? 'Supplier')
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
            $where = Refs::name('sales', 'location', $invoice->location_ref);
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
