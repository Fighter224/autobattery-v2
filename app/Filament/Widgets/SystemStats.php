<?php

namespace App\Filament\Widgets;

use App\Link\Summary;
use App\Support\Numbers;
use App\Support\Staff;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** The headline figures of the open system, the same ones HQ sees. */
class SystemStats extends StatsOverviewWidget
{
    protected ?string $pollingInterval = '60s';

    private const ICONS = [
        'Open purchase orders' => 'heroicon-o-clipboard-document-list', 'Goods received this month' => 'heroicon-o-truck',
        'Units in stock' => 'heroicon-o-cube', 'Stock value' => 'heroicon-o-banknotes', 'Below reorder level' => 'heroicon-o-exclamation-triangle',
        'Active products' => 'heroicon-o-battery-100', 'Sales today' => 'heroicon-o-shopping-cart', 'Sales this month' => 'heroicon-o-chart-bar',
        'Customers owe' => 'heroicon-o-clock', 'Unpaid supplier bills' => 'heroicon-o-document-text', 'Bills overdue' => 'heroicon-o-exclamation-circle',
        'Expenses this month' => 'heroicon-o-receipt-percent', 'Active locations' => 'heroicon-o-map-pin', 'Active staff' => 'heroicon-o-users',
    ];

    private const WARN_WHEN_ABOVE_ZERO = ['Below reorder level', 'Bills overdue'];

    protected function getStats(): array
    {
        $system = Filament::getCurrentPanel()->getId();
        $summary = Summary::for($system, $system === 'sales' && Staff::ownBranchOnly() ? (Staff::locationId() ?? '-') : null);

        return array_map(function (array $m) {
            $stat = Stat::make($m['label'], $m['format'] === 'money' ? Numbers::money($m['value']) : number_format((float) $m['value']))
                ->icon(self::ICONS[$m['label']] ?? null);
            if (in_array($m['label'], self::WARN_WHEN_ABOVE_ZERO, true) && $m['value'] > 0) {
                $stat->description('Needs attention')->descriptionIcon('heroicon-m-exclamation-triangle')->color('danger');
            }

            return $stat;
        }, $summary['metrics']);
    }

    protected function getColumns(): int
    {
        return count(Summary::for(Filament::getCurrentPanel()->getId())['metrics']) >= 4 ? 4 : 3;
    }
}
