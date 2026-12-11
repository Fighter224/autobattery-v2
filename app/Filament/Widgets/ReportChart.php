<?php

namespace App\Filament\Widgets;

use App\Link\Link;
use App\Support\Systems;
use Filament\Widgets\ChartWidget;
use Throwable;

/**
 * One dashboard chart. The figures come from the system that owns the data, through the data link (a direct call when
 * that system runs on this computer), so the HQ dashboard can show charts of every system.
 *
 * Used as ReportChart::make(['system' => 'sales', 'report' => 'sales_by_day', 'title' => '...', 'chartType' => 'line']).
 */
class ReportChart extends ChartWidget
{
    public string $system = '';

    public string $report = '';

    public string $title = '';

    public string $chartType = 'bar';

    public ?string $note = null;

    /** Only this branch's figures (a branch account's own dashboard). */
    public ?string $branch = null;

    public ?string $offline = null;

    public bool $wide = false;

    protected ?string $maxHeight = '280px';

    protected ?string $pollingInterval = null;

    /** Series colours: readable on white, one per series, in this order. */
    private const PALETTE = ['#2563eb', '#16a34a', '#f59e0b', '#dc2626', '#7c3aed', '#0891b2', '#db2777', '#65a30d', '#ea580c', '#475569'];

    public function getColumnSpan(): int|string|array
    {
        return $this->wide ? 'full' : 1;
    }

    public function getHeading(): string
    {
        return $this->title;
    }

    public function getDescription(): ?string
    {
        return $this->offline ?? $this->note;
    }

    protected function getType(): string
    {
        return $this->chartType === 'horizontal' ? 'bar' : $this->chartType;
    }

    protected function getData(): array
    {
        try {
            $report = Link::call($this->system, 'report', ['name' => $this->report, 'branch' => $this->branch]);
            $this->offline = null;
        } catch (Throwable) {
            $this->offline = Systems::label($this->system).' cannot be reached right now, so this chart is empty.';
            $report = ['labels' => [], 'series' => []];
        }

        $round = in_array($this->chartType, ['doughnut', 'pie', 'polarArea'], true);
        $datasets = [];
        $i = 0;
        foreach ($report['series'] as $name => $values) {
            $colour = $round ? array_slice(self::PALETTE, 0, count($values)) : self::PALETTE[$i % count(self::PALETTE)];
            $datasets[] = ['label' => $name, 'data' => $values, 'backgroundColor' => $round ? $colour : $colour.($this->chartType === 'line' ? '22' : 'cc'),
                'borderColor' => $round ? '#ffffff' : $colour, 'borderWidth' => 2, 'fill' => $this->chartType === 'line', 'tension' => 0.3, 'pointRadius' => 2];
            $i++;
        }

        return ['labels' => $report['labels'], 'datasets' => $datasets];
    }

    protected function getOptions(): array
    {
        $round = in_array($this->chartType, ['doughnut', 'pie', 'polarArea'], true);
        if ($this->chartType === 'horizontal') {
            return ['indexAxis' => 'y', 'plugins' => ['legend' => ['display' => false]],
                'scales' => ['x' => ['beginAtZero' => true, 'grid' => ['color' => '#eef0f3']], 'y' => ['grid' => ['display' => false]]]];
        }

        return $round
            ? ['plugins' => ['legend' => ['position' => 'right']], 'cutout' => '60%']
            : ['plugins' => ['legend' => ['display' => count($this->getCachedData()['datasets'] ?? []) > 1]],
                'scales' => ['y' => ['beginAtZero' => true, 'grid' => ['color' => '#eef0f3']], 'x' => ['grid' => ['display' => false]]]];
    }
}
