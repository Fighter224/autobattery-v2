<?php

namespace App\Systems\Accounting\Filament\Widgets;

use App\Systems\Accounting\Actions\ProfitAndLoss;
use Filament\Widgets\ChartWidget;

/** The last six months of profit and loss, on the Profit & loss page. Same look as the dashboard charts (ReportChart). */
class ProfitTrend extends ChartWidget
{
    protected static bool $isDiscovered = false;

    /** Location id, or null for every branch. */
    public ?string $branch = null;

    public ?string $offline = null;

    protected ?string $heading = 'Last six months';

    protected ?string $maxHeight = '300px';

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    private const COLOURS = ['Sales revenue' => '#2563eb', 'Cost of batteries sold' => '#f59e0b', 'Running costs' => '#dc2626', 'Net profit' => '#16a34a'];

    public function getDescription(): ?string
    {
        return $this->offline ?? 'Net profit is shown only for months where every figure arrived.';
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        $trend = ProfitAndLoss::trend($this->branch);
        $this->offline = $trend['missing'] ? 'Data can\'t be fetched from '.implode(' and ', array_map('ucfirst', array_keys($trend['missing'])))
            .', so those lines and net profit are empty. Use Try again above.' : null;

        $datasets = [];
        foreach ($trend['series'] as $name => $values) {
            $colour = self::COLOURS[$name];
            $datasets[] = ['label' => $name, 'data' => $values, 'backgroundColor' => $colour.'22', 'borderColor' => $colour,
                'borderWidth' => $name === 'Net profit' ? 3 : 2, 'fill' => false, 'tension' => 0.3, 'pointRadius' => 3];
        }

        return ['labels' => $trend['labels'], 'datasets' => $datasets];
    }

    protected function getOptions(): array
    {
        return ['plugins' => ['legend' => ['display' => true]],
            'scales' => ['y' => ['grid' => ['color' => '#eef0f3']], 'x' => ['grid' => ['display' => false]]]];
    }
}
