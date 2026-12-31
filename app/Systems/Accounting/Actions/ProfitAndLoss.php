<?php

namespace App\Systems\Accounting\Actions;

use App\Link\Link;
use App\Link\Refs;
use App\Support\Systems;
use App\Systems\Accounting\Models\OperatingExpense;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Profit and loss for a period. Sales answers its revenue and Inventory the cost of the batteries sold, live through
 * the data link; running costs are Accounting's own. Nothing is saved. Supplier bills are left out on purpose: stock is
 * counted as a cost when it is sold, not when it is bought.
 *
 * When Sales or Inventory does not answer, its line is null and named in 'missing', and net profit stays null:
 * a profit worked out from missing figures would be wrong.
 */
final class ProfitAndLoss
{
    /** @return array<string, string> location id => name, for the branches Accounting knows */
    public static function branches(): array
    {
        return Refs::all('accounting', 'location')->sortBy('name')
            ->filter(fn ($r) => ($r->payload['location_type'] ?? null) === 'branch')
            ->mapWithKeys(fn ($r) => [$r->id => $r->name])->all();
    }

    /**
     * $from and $to: Y-m-d, both days included. $missing: systems that just did not answer (system => message), which are
     * not asked again, so a page with one of them switched off waits for it only once.
     */
    public static function for(string $from, string $to, ?string $branch = null, array $missing = []): array
    {
        $ask = ['from' => $from, 'to' => $to, 'branch' => $branch];
        $revenue = self::total(self::ask('sales', 'revenue', $ask, $missing));
        $cost = self::total(self::ask('inventory', 'cost_of_sales', $ask, $missing));

        $expenses = [];
        foreach (self::expenses($from, $to, $branch)->groupBy('category') as $category => $rows) {
            $expenses[OperatingExpense::CATEGORIES[$category] ?? ucfirst($category)] = round($rows->sum(fn ($e) => (float) $e->amount), 2);
        }
        arsort($expenses);
        $running = round(array_sum($expenses), 2);

        $gross = $revenue !== null && $cost !== null ? round($revenue - $cost, 2) : null;

        return [
            'revenue' => $revenue, 'cost_of_sales' => $cost, 'gross_profit' => $gross,
            'gross_margin' => $gross !== null && $revenue > 0 ? round($gross / $revenue * 100, 1) : null,
            'expenses' => $expenses, 'running_costs' => $running,
            'net_profit' => $gross !== null ? round($gross - $running, 2) : null,
            'missing' => $missing,
        ];
    }

    /** Expenses in the period nobody has approved yet: they are not in the figures. @return array{count: int, total: float} */
    public static function waiting(string $from, string $to, ?string $branch = null): array
    {
        $rows = self::expenses($from, $to, $branch, 'submitted');

        return ['count' => $rows->count(), 'total' => round($rows->sum(fn ($e) => (float) $e->amount), 2)];
    }

    /** $months months, the last one being $last (Y-m, or this month). A month's net profit is null when a part did not arrive. */
    public static function trend(?string $branch = null, int $months = 6, ?string $last = null, array $missing = []): array
    {
        $end = $last ? Carbon::createFromFormat('!Y-m', $last) : now()->startOfMonth();
        $start = $end->copy()->subMonths($months - 1);
        $keys = array_map(fn ($i) => $start->copy()->addMonths($i)->format('Y-m'), range(0, $months - 1));
        $ask = ['from' => $start->toDateString(), 'to' => $end->copy()->endOfMonth()->toDateString(), 'branch' => $branch];
        $revenue = self::ask('sales', 'revenue', $ask, $missing)['by_month'] ?? null;
        $cost = self::ask('inventory', 'cost_of_sales', $ask, $missing)['by_month'] ?? null;
        $running = self::expenses($ask['from'], $ask['to'], $branch)
            ->groupBy(fn ($e) => $e->incurred_at->format('Y-m'))->map(fn ($rows) => $rows->sum(fn ($e) => (float) $e->amount));

        $series = ['Sales revenue' => [], 'Cost of batteries sold' => [], 'Running costs' => [], 'Net profit' => []];
        foreach ($keys as $k) {
            $r = $revenue === null ? null : (float) ($revenue[$k] ?? 0);
            $c = $cost === null ? null : (float) ($cost[$k] ?? 0);
            $e = round((float) ($running[$k] ?? 0), 2);
            $series['Sales revenue'][] = $r;
            $series['Cost of batteries sold'][] = $c;
            $series['Running costs'][] = $e;
            $series['Net profit'][] = $r !== null && $c !== null ? round($r - $c - $e, 2) : null;
        }

        return ['labels' => array_map(fn ($k) => Carbon::createFromFormat('!Y-m', $k)->format('M Y'), $keys), 'keys' => $keys, 'series' => $series, 'missing' => $missing];
    }

    private static function expenses(string $from, string $to, ?string $branch, string $status = 'approved')
    {
        return OperatingExpense::where('status', $status)
            ->where('incurred_at', '>=', Carbon::parse($from)->startOfDay())->where('incurred_at', '<', Carbon::parse($to)->addDay()->startOfDay())
            ->when($branch, fn ($q, $b) => $q->where('location_ref', $b))->get(['category', 'amount', 'incurred_at']);
    }

    private static function total(?array $answer): ?float
    {
        return $answer === null ? null : round((float) ($answer['total'] ?? 0), 2);
    }

    private static function ask(string $system, string $name, array $data, array &$missing): ?array
    {
        if (isset($missing[$system])) {
            return null;
        }
        try {
            return Link::call($system, 'figures', ['name' => $name] + $data);
        } catch (Throwable $e) {
            report($e);
            $missing[$system] = Systems::label($system).': '.$e->getMessage();

            return null;
        }
    }
}
