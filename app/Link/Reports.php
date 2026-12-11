<?php

namespace App\Link;

use App\Systems\Accounting\Models\OperatingExpense;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Inventory\Models\StockBalance;
use App\Systems\Inventory\Models\StockMovement;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\Receipt;
use App\Systems\Sales\Models\Invoice;
use App\Systems\Sales\Models\InvoiceItem;
use App\Systems\Sales\Models\Payment;
use InvalidArgumentException;

/**
 * Figures for the dashboard charts. Each system answers for its own data, through the data link, so HQ can chart the
 * others too. Grouping is done here in PHP, so the same code works on MySQL, PostgreSQL and SQL Server.
 *
 * Every report returns ['labels' => [...], 'series' => ['Series name' => [values in label order]]].
 */
final class Reports
{
    public const ALL = [
        'procurement' => ['received_by_month', 'orders_by_status'],
        'inventory' => ['stock_value_by_brand', 'stock_by_location', 'movements_by_day'],
        'sales' => ['sales_by_day', 'sales_by_branch', 'top_batteries', 'payment_methods'],
        'accounting' => ['expenses_by_category', 'bills_by_age'],
    ];

    /** Branch whose figures are asked for; null means every branch. Only the Sales reports use it. */
    private static ?string $branch = null;

    public static function run(string $system, string $name, ?string $branch = null): array
    {
        self::$branch = $branch;
        if (! in_array($name, self::ALL[$system] ?? [], true)) {
            throw new InvalidArgumentException("Unknown report $system:$name");
        }

        return self::$name();
    }

    /** Value of goods received in each of the last six months. */
    private static function received_by_month(): array
    {
        $months = self::months(6);
        $rows = Receipt::where('status', 'posted')->where('received_at', '>=', now()->subMonths(5)->startOfMonth())->get(['received_at', 'total_cost']);

        return self::sumBy($months, $rows, fn ($r) => $r->received_at->format('M Y'), fn ($r) => (float) $r->total_cost, 'Goods received (RM)');
    }

    private static function orders_by_status(): array
    {
        $counts = PurchaseOrder::query()->get(['status'])->countBy('status');
        $labels = array_values(PurchaseOrder::STATUSES);

        return ['labels' => $labels, 'series' => ['Purchase orders' => array_map(fn ($k) => $counts[$k] ?? 0, array_keys(PurchaseOrder::STATUSES))]];
    }

    /** Stock value (on hand × average cost) per battery brand. */
    private static function stock_value_by_brand(): array
    {
        $totals = StockBalance::with('product:id,brand')->where('on_hand', '>', 0)->get()
            ->groupBy(fn ($b) => $b->product?->brand ?? 'Unknown')
            ->map(fn ($rows) => round($rows->sum(fn ($b) => $b->on_hand * (float) $b->avg_cost), 2))
            ->sortDesc()->take(8);

        return ['labels' => $totals->keys()->all(), 'series' => ['Stock value (RM)' => $totals->values()->all()]];
    }

    /** Units in stock at the ten fullest locations. */
    private static function stock_by_location(): array
    {
        $totals = StockBalance::query()->get(['location_ref', 'on_hand'])->groupBy('location_ref')
            ->map(fn ($rows) => (int) $rows->sum('on_hand'))->sortDesc()->take(10);

        return ['labels' => $totals->keys()->map(fn ($id) => Refs::name('inventory', 'location', $id) ?? 'Unknown')->all(), 'series' => ['Units' => $totals->values()->all()]];
    }

    /** Units in and out of stock, all locations, the last 14 days. */
    private static function movements_by_day(): array
    {
        $days = self::days(14);
        $rows = StockMovement::where('occurred_at', '>=', today()->subDays(13))->get(['occurred_at', 'quantity', 'movement_type']);
        $in = self::sumBy($days, $rows->where('quantity', '>', 0)->where('movement_type', '!=', 'transfer_in'), fn ($m) => $m->occurred_at->format('d M'), fn ($m) => $m->quantity, 'in');
        $out = self::sumBy($days, $rows->where('quantity', '<', 0)->where('movement_type', '!=', 'transfer_out'), fn ($m) => $m->occurred_at->format('d M'), fn ($m) => -$m->quantity, 'out');

        return ['labels' => $days, 'series' => ['Into the business' => $in['series']['in'], 'Out (sold or written off)' => $out['series']['out']]];
    }

    /** Net sales of issued and completed invoices, the last 30 days. */
    private static function sales_by_day(): array
    {
        $days = self::days(30);
        $rows = self::sold()->where('issued_at', '>=', today()->subDays(29))->get(['issued_at', 'net_total']);

        return self::sumBy($days, $rows, fn ($i) => $i->issued_at->format('d M'), fn ($i) => (float) $i->net_total, 'Sales (RM)');
    }

    /** Net sales of each branch this month. */
    private static function sales_by_branch(): array
    {
        $totals = self::sold()->where('issued_at', '>=', now()->startOfMonth())->get(['location_ref', 'net_total'])
            ->groupBy('location_ref')->map(fn ($rows) => round($rows->sum(fn ($i) => (float) $i->net_total), 2))->sortDesc()->take(10);

        return ['labels' => $totals->keys()->map(fn ($id) => Refs::name('sales', 'location', $id) ?? 'Unknown')->all(), 'series' => ['Sales this month (RM)' => $totals->values()->all()]];
    }

    /** Best-selling batteries this month, by units. */
    private static function top_batteries(): array
    {
        $ids = self::sold()->where('issued_at', '>=', now()->startOfMonth())->pluck('id');
        $totals = InvoiceItem::whereIn('invoice_id', $ids)->get(['sku', 'quantity'])->groupBy('sku')
            ->map(fn ($rows) => (int) $rows->sum('quantity'))->sortDesc()->take(8);

        return ['labels' => $totals->keys()->all(), 'series' => ['Units sold' => $totals->values()->all()]];
    }

    private static function payment_methods(): array
    {
        $totals = Payment::where('paid_at', '>=', now()->startOfMonth())
            ->when(self::$branch, fn ($q, $b) => $q->whereHas('invoice', fn ($i) => $i->where('location_ref', $b)))->get(['method', 'amount'])->groupBy('method')
            ->map(fn ($rows) => round($rows->sum(fn ($p) => (float) $p->amount), 2));

        return ['labels' => array_values(Payment::METHODS), 'series' => ['Received (RM)' => array_map(fn ($k) => $totals[$k] ?? 0, array_keys(Payment::METHODS))]];
    }

    /** Approved running costs this month, by category. */
    private static function expenses_by_category(): array
    {
        $totals = OperatingExpense::where('status', 'approved')->where('incurred_at', '>=', now()->startOfMonth())->get(['category', 'amount'])
            ->groupBy('category')->map(fn ($rows) => round($rows->sum(fn ($e) => (float) $e->amount), 2));

        return ['labels' => array_values(OperatingExpense::CATEGORIES),
            'series' => ['Spent (RM)' => array_map(fn ($k) => $totals[$k] ?? 0, array_keys(OperatingExpense::CATEGORIES))]];
    }

    /** What is still owed to suppliers, by how late it is. */
    private static function bills_by_age(): array
    {
        $labels = ['Not due yet', '1–30 days late', '31–60 days late', 'Over 60 days late'];
        $totals = array_fill(0, 4, 0.0);
        foreach (SupplierBill::whereIn('status', ['unpaid', 'partial'])->get() as $bill) {
            $late = (int) $bill->due_date->diffInDays(today(), false);
            $totals[$late <= 0 ? 0 : ($late <= 30 ? 1 : ($late <= 60 ? 2 : 3))] += $bill->outstanding();
        }

        return ['labels' => $labels, 'series' => ['Owed (RM)' => array_map(fn ($v) => round($v, 2), $totals)]];
    }

    private static function sold()
    {
        return Invoice::whereIn('status', ['issued', 'completed'])->when(self::$branch, fn ($q, $b) => $q->where('location_ref', $b));
    }

    private static function days(int $count): array
    {
        return array_map(fn ($i) => today()->subDays($count - 1 - $i)->format('d M'), range(0, $count - 1));
    }

    private static function months(int $count): array
    {
        return array_map(fn ($i) => now()->startOfMonth()->subMonths($count - 1 - $i)->format('M Y'), range(0, $count - 1));
    }

    private static function sumBy(array $labels, iterable $rows, callable $key, callable $value, string $series): array
    {
        $totals = array_fill_keys($labels, 0);
        foreach ($rows as $row) {
            $k = $key($row);
            if (array_key_exists($k, $totals)) {
                $totals[$k] += $value($row);
            }
        }

        return ['labels' => $labels, 'series' => [$series => array_map(fn ($v) => is_float($v) ? round($v, 2) : $v, array_values($totals))]];
    }
}
