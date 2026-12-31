<?php

namespace App\Systems\Accounting\Filament\Widgets;

use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;

/** Sales next to costs, month by month, on the Profit & loss page. The page asks for the figures and hands them over in $trend. */
class ProfitTrend extends ChartWidget
{
    protected static bool $isDiscovered = false;

    /** ProfitAndLoss::trend() */
    public array $trend = [];

    protected ?string $heading = 'Sales against costs';

    protected ?string $description = 'When the costs bar is taller than the sales bar, that month lost money.';

    protected ?string $maxHeight = '280px';

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    /** Name => colour and which bar it is in. The same colours as the statement (.ab-pl). */
    private const BARS = [
        'Sales revenue' => ['#257de0', 'sales'],
        'Cost of batteries sold' => ['#f47230', 'costs'],
        'Running costs' => ['#00b894', 'costs'],
    ];

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $datasets = [];
        foreach (self::BARS as $name => [$colour, $stack]) {
            $datasets[] = ['label' => $name === 'Sales revenue' ? 'Sales' : $name, 'data' => $this->trend['series'][$name] ?? [], 'stack' => $stack,
                'backgroundColor' => $colour, 'hoverBackgroundColor' => $colour, 'borderColor' => '#ffffff', 'borderWidth' => $name === 'Running costs' ? ['bottom' => 2] : 0,
                'borderSkipped' => false, 'borderRadius' => $name === 'Cost of batteries sold' ? 0 : ['topLeft' => 4, 'topRight' => 4],
                'maxBarThickness' => 24, 'categoryPercentage' => 0.6, 'barPercentage' => 0.92];
        }

        return ['labels' => $this->trend['labels'] ?? [], 'datasets' => $datasets];
    }

    protected function getOptions(): RawJs
    {
        return RawJs::make(<<<'JS'
            {
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { display: true, position: 'top', align: 'start', labels: { boxWidth: 10, boxHeight: 10, padding: 16, color: '#475569' } },
                    tooltip: { callbacks: {
                        label: (c) => ' ' + c.dataset.label + ': RM ' + Number(c.parsed.y).toLocaleString('en-MY', { minimumFractionDigits: 2 }),
                        footer: (items) => {
                            if (items.length < 3) return ''
                            const net = items.reduce((sum, i) => sum + (i.dataset.stack === 'sales' ? i.parsed.y : -i.parsed.y), 0)
                            return (net < 0 ? 'Net loss: RM ' : 'Net profit: RM ') + Math.abs(net).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
                        },
                    } },
                },
                scales: {
                    x: { stacked: true, grid: { display: false }, ticks: { color: '#475569' } },
                    y: { stacked: true, beginAtZero: true, border: { display: false }, grid: { color: '#e8ebef' },
                        ticks: { color: '#475569', maxTicksLimit: 6, callback: (v) => 'RM ' + (Math.abs(v) >= 1000 ? (v / 1000).toLocaleString('en-MY') + 'K' : v) } },
                },
            }
        JS);
    }
}
