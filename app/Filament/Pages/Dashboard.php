<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\Attention;
use App\Filament\Widgets\LinkStatus;
use App\Filament\Widgets\ReportChart;
use App\Filament\Widgets\SystemsOverview;
use App\Filament\Widgets\SystemStats;
use App\Support\Staff;
use App\Systems\Sales\Filament\Pages\NewSale;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard as BaseDashboard;

/** Each system's front page: headline figures, charts, the work waiting, and the state of the data link. */
class Dashboard extends BaseDashboard
{
    public function getWidgets(): array
    {
        $panel = Filament::getCurrentPanel()->getId();
        // A branch account's Sales dashboard shows its own branch.
        $branch = $panel === 'sales' && Staff::ownBranchOnly() ? (Staff::locationId() ?? '-') : null;
        $chart = fn (string $system, string $report, string $title, string $type = 'bar', bool $wide = false, ?string $note = null) => ReportChart::make(
            ['system' => $system, 'report' => $report, 'title' => $title, 'chartType' => $type, 'wide' => $wide, 'note' => $note,
                'branch' => $system === 'sales' ? $branch : null]);

        return match ($panel) {
            'hq' => [
                SystemsOverview::class,
                $chart('sales', 'sales_by_day', 'Sales, last 30 days', 'line', true, 'From the Sales system'),
                $chart('sales', 'sales_by_branch', 'Sales by branch this month', 'horizontal', false, 'From the Sales system'),
                $chart('inventory', 'stock_by_location', 'Units in stock by location', 'horizontal', false, 'From the Inventory system'),
                $chart('procurement', 'received_by_month', 'Goods received per month', 'bar', false, 'From the Procurement system'),
                $chart('accounting', 'expenses_by_category', 'Running costs this month', 'doughnut', false, 'From the Accounting system'),
            ],
            'procurement' => [
                SystemStats::class,
                $chart('procurement', 'received_by_month', 'Goods received per month'),
                $chart('procurement', 'orders_by_status', 'Purchase orders by status', 'doughnut'),
                Attention::class,
                LinkStatus::class,
            ],
            'inventory' => [
                SystemStats::class,
                $chart('inventory', 'movements_by_day', 'Units in and out, last 14 days', 'line', true),
                $chart('inventory', 'stock_value_by_brand', 'Stock value by brand'),
                $chart('inventory', 'stock_by_location', 'Units in stock by location', 'horizontal'),
                Attention::class,
                LinkStatus::class,
            ],
            'sales' => [
                SystemStats::class,
                $chart('sales', 'sales_by_day', 'Sales, last 30 days', 'line', true),
                $chart('sales', 'top_batteries', 'Best sellers this month (units)', 'horizontal'),
                $chart('sales', 'payment_methods', 'Payments this month', 'doughnut'),
                Attention::class,
                LinkStatus::class,
            ],
            'accounting' => [
                SystemStats::class,
                $chart('accounting', 'expenses_by_category', 'Running costs this month', 'doughnut'),
                $chart('accounting', 'bills_by_age', 'Owed to suppliers, by how late'),
                Attention::class,
                LinkStatus::class,
            ],
        };
    }

    protected function getHeaderActions(): array
    {
        return Filament::getCurrentPanel()->getId() === 'sales'
            ? [Action::make('newSale')->label('New sale')->icon('heroicon-o-shopping-cart')->size('lg')->url(NewSale::getUrl())]
            : [];
    }

    public function getColumns(): int|array
    {
        return ['md' => 2];
    }
}
