<?php

namespace App\Systems\Accounting\Filament\Pages;

use App\Link\Link;
use App\Link\Tables;
use App\Support\Systems;
use Filament\Pages\Page;
use Throwable;

/** Sales invoices, read live from Sales each time the page is shown. Nothing is copied or changed here. */
class SalesInvoices extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static string|\UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Sales invoices';

    protected static ?string $title = 'Sales invoices';

    protected static ?string $slug = 'sales-invoices';

    protected string $view = 'filament.pages.sales-invoices';

    protected ?string $subheading = 'Read straight from Sales. Issued invoices are the ones customers still owe.';

    public const TABS = ['issued' => 'Issued (still owed)', 'completed' => 'Completed', 'cancelled' => 'Cancelled', 'all' => 'All'];

    public string $status = 'issued';

    public string $search = '';

    public int $page = 1;

    public function updated(string $property): void
    {
        if ($property !== 'page') {
            $this->page = 1;
        }
    }

    public function show(string $status): void
    {
        $this->status = isset(self::TABS[$status]) ? $status : 'issued';
        $this->page = 1;
    }

    public function goTo(int $page): void
    {
        $this->page = max(1, $page);
    }

    protected function getViewData(): array
    {
        $status = isset(self::TABS[$this->status]) ? $this->status : 'issued';
        $data = $totals = $error = null;
        try {
            $data = Tables::ask('sales', 'accounting', ['name' => 'invoices', 'search' => $this->search, 'page' => $this->page,
                'filters' => $status === 'all' ? [] : ['status' => $status]]);
            $totals = Link::call('sales', 'figures', ['name' => 'invoice_totals'])['statuses'] ?? [];
        } catch (Throwable $e) {
            report($e);
            $error = $e->getMessage();
        }

        return ['tabs' => self::TABS, 'current' => $status, 'data' => $data, 'totals' => $totals, 'error' => $error,
            'from' => Systems::runsHere('sales') ? 'this computer' : config('autobattery.urls.sales'), 'time' => now()->format('H:i:s')];
    }
}
