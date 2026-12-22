<?php

namespace App\Systems\Accounting\Filament\Pages;

use App\Systems\Accounting\Actions\ProfitAndLoss;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;

/** Profit and loss for a month or any dates, every branch or one. Sales and Inventory figures are read live. */
class ProfitLoss extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Profit & loss';

    protected static ?string $title = 'Profit & loss';

    protected static ?string $slug = 'profit-loss';

    protected string $view = 'filament.pages.profit-loss';

    protected ?string $subheading = 'Sales and cost of batteries sold are read live from Sales and Inventory. Supplier bills are not here: stock is counted as a cost when it is sold, not when it is bought.';

    /** month or dates */
    public string $mode = 'month';

    /** Y-m */
    public string $month = '';

    public string $from = '';

    public string $to = '';

    /** Location id, or empty for every branch. */
    public string $branch = '';

    /** Counts Try again, so the chart asks again too. */
    public int $tries = 0;

    public function tryAgain(): void
    {
        $this->tries++;
    }

    public function mount(): void
    {
        $this->month = now()->format('Y-m');
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = today()->toDateString();
    }

    /** @return array{0: string, 1: string} first and last day, Y-m-d */
    public function period(): array
    {
        $day = fn (string $v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? Carbon::createFromFormat('!Y-m-d', $v) : null;
        if ($this->mode === 'dates' && ($from = $day($this->from)) && ($to = $day($this->to))) {
            return $from->lte($to) ? [$from->toDateString(), $to->toDateString()] : [$to->toDateString(), $from->toDateString()];
        }
        $month = preg_match('/^\d{4}-\d{2}$/', $this->month) ? Carbon::createFromFormat('!Y-m', $this->month) : now()->startOfMonth();

        return [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()];
    }

    protected function getViewData(): array
    {
        $branches = ProfitAndLoss::branches();
        // The browser sends the choice, so only accept a branch Accounting knows.
        $branch = isset($branches[$this->branch]) ? $this->branch : null;
        [$from, $to] = $this->period();

        return ['branches' => $branches, 'branchId' => $branch, 'from' => $from, 'to' => $to,
            'pl' => ProfitAndLoss::for($from, $to, $branch), 'time' => now()->format('H:i:s'),
            'label' => Carbon::parse($from)->format('d M Y').' – '.Carbon::parse($to)->format('d M Y')];
    }
}
