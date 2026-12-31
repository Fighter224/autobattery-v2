<?php

namespace App\Link;

use App\Systems\Inventory\Models\StockMovement;
use App\Systems\Sales\Models\Invoice;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Money figures a system answers for its own data, for another system's report (Accounting's profit and loss).
 * Nothing is saved by the system that asks. Grouping is done here in PHP, so it works on every database.
 *
 *   sales:revenue             net sales of issued and completed invoices issued between two dates
 *   inventory:cost_of_sales   cost of the batteries sold between two dates, without sales cancelled later
 *   sales:invoice_totals      count, total, paid and still to pay of the invoices in each status
 *
 * Dates are Y-m-d, both days included. revenue and cost_of_sales return ['total' => ..., 'by_month' => ['Y-m' => ...]].
 */
final class Figures
{
    public const ALL = [
        'sales' => ['revenue', 'invoice_totals'],
        'inventory' => ['cost_of_sales'],
    ];

    public static function run(string $system, string $name, array $data): array
    {
        if (! in_array($name, self::ALL[$system] ?? [], true)) {
            throw new InvalidArgumentException("Unknown figure $system:$name");
        }
        $branch = ($data['branch'] ?? null) ?: null;

        return match ($name) {
            'revenue' => self::revenue(...self::range($data), branch: $branch),
            'cost_of_sales' => self::costOfSales(...self::range($data), branch: $branch),
            'invoice_totals' => self::invoiceTotals(),
        };
    }

    private static function revenue(Carbon $from, Carbon $until, ?string $branch): array
    {
        $rows = Invoice::whereIn('status', ['issued', 'completed'])->where('issued_at', '>=', $from)->where('issued_at', '<', $until)
            ->when($branch, fn ($q, $b) => $q->where('location_ref', $b))->get(['issued_at', 'net_total']);

        return self::byMonth($rows, fn ($i) => $i->issued_at, fn ($i) => (float) $i->net_total);
    }

    /**
     * Batteries leave at their average cost. A cancelled sale is left out of the month it was made in, the same as its invoice in
     * revenue; otherwise that month keeps a cost without a sale, and the month it was cancelled in gets a profit from nothing.
     */
    private static function costOfSales(Carbon $from, Carbon $until, ?string $branch): array
    {
        $rows = StockMovement::where('movement_type', 'sale')->where('occurred_at', '>=', $from)->where('occurred_at', '<', $until)
            ->when($branch, fn ($q, $b) => $q->where('location_ref', $b))
            ->whereNotIn('source_ref', StockMovement::where('movement_type', 'return')->whereNotNull('source_ref')->select('source_ref'))->get(['occurred_at', 'quantity', 'unit_cost']);

        return self::byMonth($rows, fn ($m) => $m->occurred_at, fn ($m) => -$m->quantity * (float) $m->unit_cost);
    }

    private static function invoiceTotals(): array
    {
        $out = [];
        foreach (Invoice::where('status', '!=', 'draft')->get(['status', 'net_total', 'paid_total'])->groupBy('status') as $status => $rows) {
            $total = $rows->sum(fn ($i) => (float) $i->net_total);
            $paid = $rows->sum(fn ($i) => (float) $i->paid_total);
            $out[$status] = ['count' => $rows->count(), 'total' => round($total, 2), 'paid' => round($paid, 2),
                'owed' => $status === 'cancelled' ? 0.0 : round($total - $paid, 2)];
        }

        return ['statuses' => $out];
    }

    /** @return array{0: Carbon, 1: Carbon} start of the first day, start of the day after the last */
    private static function range(array $data): array
    {
        try {
            $from = Carbon::createFromFormat('!Y-m-d', (string) ($data['from'] ?? ''));
            $to = Carbon::createFromFormat('!Y-m-d', (string) ($data['to'] ?? ''));
        } catch (\Throwable) {
            throw new InvalidArgumentException('Dates must be given as Y-m-d.');
        }
        if (! $from || ! $to) {
            throw new InvalidArgumentException('Dates must be given as Y-m-d.');
        }

        return [$from, $to->addDay()];
    }

    private static function byMonth(iterable $rows, callable $date, callable $value): array
    {
        $months = [];
        $total = 0.0;
        foreach ($rows as $row) {
            $key = $date($row)->format('Y-m');
            $months[$key] = ($months[$key] ?? 0) + $value($row);
            $total += $value($row);
        }
        ksort($months);

        return ['total' => round($total, 2), 'by_month' => array_map(fn ($v) => round($v, 2), $months)];
    }
}
