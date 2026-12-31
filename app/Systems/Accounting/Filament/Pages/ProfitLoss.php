<?php

namespace App\Systems\Accounting\Filament\Pages;

use App\Systems\Accounting\Actions\ProfitAndLoss;
use App\Systems\Accounting\Filament\Resources\OperatingExpenses\OperatingExpenseResource;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;

/** Profit and loss for a month, a year or any dates, every branch or one, next to the period before. Sales and Inventory figures are read live. */
class ProfitLoss extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Profit & loss';

    protected static ?string $title = 'Profit & loss';

    protected static ?string $slug = 'profit-loss';

    protected string $view = 'filament.pages.profit-loss';

    /** month, year or dates */
    public string $mode = 'month';

    /** Y-m */
    public string $month = '';

    /** Y */
    public string $year = '';

    public string $from = '';

    public string $to = '';

    /** Location id, or empty for every branch. */
    public string $branch = '';

    public function mount(): void
    {
        $this->month = now()->format('Y-m');
        $this->year = now()->format('Y');
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = today()->toDateString();
    }

    /** Every request reads the figures again, so there is nothing else to do. */
    public function tryAgain(): void {}

    /** One month or year back (-1) or forward (1), never past today. */
    public function step(int $by): void
    {
        $by = $by < 0 ? -1 : 1;
        if ($this->mode === 'year') {
            $this->year = (string) min((int) $this->start()->format('Y') + $by, now()->year);
        } elseif ($this->mode === 'month') {
            $this->month = min($this->start()->addMonths($by)->format('Y-m'), now()->format('Y-m'));
        }
    }

    /** A month picked in the month list. */
    public function openMonth(string $month): void
    {
        [$this->mode, $this->month] = ['month', $month];
    }

    private function start(): Carbon
    {
        return Carbon::parse($this->period()[0]);
    }

    /** @return array{0: string, 1: string} first and last day, Y-m-d */
    public function period(): array
    {
        $day = fn (string $v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? Carbon::createFromFormat('!Y-m-d', $v) : null;
        if ($this->mode === 'dates' && ($from = $day($this->from)) && ($to = $day($this->to))) {
            return $from->lte($to) ? [$from->toDateString(), $to->toDateString()] : [$to->toDateString(), $from->toDateString()];
        }
        if ($this->mode === 'year') {
            $year = preg_match('/^(19|20)\d{2}$/', $this->year) ? $this->year : now()->format('Y');

            return ["$year-01-01", "$year-12-31"];
        }
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month) ? Carbon::createFromFormat('!Y-m', $this->month) : now()->startOfMonth();

        return [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()];
    }

    /**
     * What to compare with: the month, year or same number of days before. A month or year that is still running is compared with
     * the same days of the one before, otherwise it would always look worse.
     *
     * @return array{0: string, 1: string}
     */
    private function before(Carbon $from, Carbon $to): array
    {
        if ($this->mode === 'dates') {
            $days = (int) round($from->diffInDays($to)) + 1;

            return [$from->copy()->subDays($days)->toDateString(), $from->copy()->subDay()->toDateString()];
        }
        $start = $this->mode === 'year' ? $from->copy()->subYear() : $from->copy()->subMonth();
        $end = $from->copy()->subDay();
        if (today()->betweenIncluded($from, $to) && ! today()->isSameDay($to)) {
            $sameDay = $this->mode === 'year' ? today()->subYearNoOverflow() : today()->subMonthNoOverflow();
            $end = $sameDay->min($end);
        }

        return [$start->toDateString(), $end->toDateString()];
    }

    private static function name(Carbon $from, Carbon $to): string
    {
        return match (true) {
            $from->day === 1 && $to->isSameDay($from->copy()->endOfMonth()) => $from->format('F Y'),
            $from->dayOfYear === 1 && $to->isSameDay($from->copy()->endOfYear()) => $from->format('Y'),
            $from->isSameDay($to) => $from->format('j M Y'),
            $from->isSameMonth($to) => $from->format('j').'–'.$to->format('j M Y'),
            $from->isSameYear($to) => $from->format('j M').' – '.$to->format('j M Y'),
            default => $from->format('j M Y').' – '.$to->format('j M Y'),
        };
    }

    /** The report for the print page, with the choices from its address. */
    public static function paper(array $choices): array
    {
        $page = new self;
        $page->mount();
        foreach (['mode', 'month', 'year', 'from', 'to', 'branch'] as $key) {
            if (is_string($choices[$key] ?? null)) {
                $page->{$key} = $choices[$key];
            }
        }

        return $page->report();
    }

    /** The statement and what it is compared with; on the page and on paper. */
    private function report(): array
    {
        $branches = ProfitAndLoss::branches();
        // The browser sends the choice, so only accept a branch Accounting knows.
        $branch = isset($branches[$this->branch]) ? $this->branch : null;
        [$from, $to] = array_map(Carbon::parse(...), $this->period());
        [$beforeFrom, $beforeTo] = array_map(Carbon::parse(...), $this->before($from, $to));

        $pl = ProfitAndLoss::for($from->toDateString(), $to->toDateString(), $branch);
        $before = ProfitAndLoss::for($beforeFrom->toDateString(), $beforeTo->toDateString(), $branch, $pl['missing']);

        return ['branches' => $branches, 'branchId' => $branch, 'start' => $from, 'end' => $to, 'label' => self::name($from, $to), 'beforeLabel' => self::name($beforeFrom, $beforeTo),
            'pl' => $pl, 'before' => $before, 'rows' => self::rows($pl, $before), 'time' => now()->format('j M Y, H:i'),
            'waiting' => ProfitAndLoss::waiting($from->toDateString(), $to->toDateString(), $branch)];
    }

    protected function getViewData(): array
    {
        $report = $this->report();
        [$from, $to] = [$report['start'], $report['end']];

        // The months up to the one shown: the whole year for a year, six otherwise.
        $last = $to->copy()->min(now()->endOfMonth());
        $trend = ProfitAndLoss::trend($report['branchId'], $this->mode === 'year' ? $last->month : 6, $last->format('Y-m'), $report['pl']['missing']);

        $months = collect(range(0, 23))->map(fn ($i) => now()->startOfMonth()->subMonths($i)->format('Y-m'))
            ->push($from->format('Y-m'))->unique()->sortDesc()->mapWithKeys(fn ($m) => [$m => Carbon::createFromFormat('!Y-m', $m)->format('F Y')])->all();
        $years = collect(range(now()->year, now()->year - 4))->push($from->year)->unique()->sortDesc()->all();

        return $report + ['months' => $months, 'years' => $years, 'latest' => $to->gte(today()), 'trend' => $trend, 'expensesUrl' => OperatingExpenseResource::getUrl(),
            'printUrl' => route('documents.profit-loss', $this->only(['mode', 'month', 'year', 'from', 'to', 'branch']))];
    }

    /**
     * The statement from sales down to net profit. Costs are negative. 'bar' is where the line's bar starts and how wide it is, in percent:
     * each cost starts where the line above it ended, so the bars walk from sales to profit.
     */
    private static function rows(array $pl, array $before): array
    {
        $minus = fn (?float $v) => $v === null ? null : 0 - $v;
        $rows = [
            ['Sales', 'sales', $pl['revenue'], $before['revenue'], 'Sales'],
            ['Cost of batteries sold', 'stock', $minus($pl['cost_of_sales']), $minus($before['cost_of_sales']), 'Inventory'],
            ['Gross profit', 'total', $pl['gross_profit'], $before['gross_profit'], null],
        ];
        foreach (array_keys($pl['expenses'] + $before['expenses']) as $category) {
            $rows[] = [$category, 'cost', $minus($pl['expenses'][$category] ?? 0.0), $minus($before['expenses'][$category] ?? 0.0), null];
        }
        $rows[] = ['Total running costs', 'subtotal', $minus($pl['running_costs']), $minus($before['running_costs']), null];
        $rows[] = ['Net profit', 'net', $pl['net_profit'], $before['net_profit'], null];

        $whole = $pl['net_profit'] !== null;
        $low = min(0, $pl['gross_profit'] ?? 0, $pl['net_profit'] ?? 0);
        $width = max($pl['revenue'] ?? 0, 0) - $low;
        $at = 0.0;

        return array_map(function ($row) use (&$at, $whole, $low, $width, $pl) {
            [$name, $kind, $now, $then, $source] = $row;
            $start = in_array($kind, ['stock', 'cost'], true) ? $at : 0.0;
            $end = $start + (float) $now;
            if (in_array($kind, ['sales', 'stock', 'cost'], true)) {
                $at = $end;
            }

            return ['name' => $name, 'kind' => $kind, 'now' => $now, 'then' => $then, 'source' => $source,
                'share' => $now !== null && $pl['revenue'] > 0 ? $now / $pl['revenue'] * 100 : null,
                'bar' => $whole && $width > 0 && $now && $kind !== 'subtotal'
                    ? [round((min($start, $end) - $low) / $width * 100, 2), round(abs($end - $start) / $width * 100, 2)] : null];
        }, $rows);
    }
}
