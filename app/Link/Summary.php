<?php

namespace App\Link;

use App\Models\Logins\HqUser;
use App\Systems\Accounting\Models\OperatingExpense;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Hq\Models\Location;
use App\Systems\Inventory\Models\Product;
use App\Systems\Inventory\Models\StockBalance;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\Receipt;
use App\Systems\Sales\Models\Invoice;
use Illuminate\Support\Facades\DB;

/** Headline figures each system gives the HQ dashboard. */
final class Summary
{
    /** $branch: one branch's figures (Sales only); null for every branch. */
    public static function for(string $system, ?string $branch = null): array
    {
        $sold = fn () => Invoice::whereIn('status', ['issued', 'completed'])->when($branch, fn ($q) => $q->where('location_ref', $branch));
        $metrics = match ($system) {
            'hq' => [
                ['Active locations', Location::where('active', true)->count(), 'number'],
                ['Active staff', HqUser::where('active', true)->count(), 'number'],
            ],
            'procurement' => [
                ['Open purchase orders', PurchaseOrder::whereIn('status', ['ordered', 'partially_received'])->count(), 'number'],
                ['Goods received this month', (float) Receipt::where('status', 'posted')->where('received_at', '>=', now()->startOfMonth())->sum('total_cost'), 'money'],
            ],
            'inventory' => [
                ['Units in stock', (int) StockBalance::sum('on_hand'), 'number'],
                ['Stock value', (float) StockBalance::where('on_hand', '>', 0)->sum(DB::raw('on_hand * avg_cost')), 'money'],
                ['Below reorder level', StockBalance::where('reorder_level', '>', 0)->whereColumn('on_hand', '<=', 'reorder_level')->count(), 'number'],
                ['Active products', Product::where('active', true)->count(), 'number'],
            ],
            'sales' => [
                ['Sales today', (float) $sold()->where('issued_at', '>=', today())->sum('net_total'), 'money'],
                ['Sales this month', (float) $sold()->where('issued_at', '>=', now()->startOfMonth())->sum('net_total'), 'money'],
                ['Customers owe', (float) Invoice::where('status', 'issued')->when($branch, fn ($q) => $q->where('location_ref', $branch))->sum(DB::raw('net_total - paid_total')), 'money'],
            ],
            'accounting' => [
                ['Unpaid supplier bills', (float) SupplierBill::whereIn('status', ['unpaid', 'partial'])->sum(DB::raw('amount - paid_amount')), 'money'],
                ['Bills overdue', SupplierBill::whereIn('status', ['unpaid', 'partial'])->where('due_date', '<', today())->count(), 'number'],
                ['Expenses this month', (float) OperatingExpense::where('status', 'approved')->where('incurred_at', '>=', now()->startOfMonth())->sum('amount'), 'money'],
            ],
        };

        return [
            'metrics' => array_map(fn ($m) => ['label' => $m[0], 'value' => $m[1], 'format' => $m[2]], $metrics),
            'waiting_events' => $system === 'hq' ? 0 : Outbox::waiting($system),
        ];
    }
}
