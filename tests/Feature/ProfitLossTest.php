<?php

namespace Tests\Feature;

use App\Link\Figures;
use App\Link\Tables;
use App\Systems\Accounting\Actions\ProfitAndLoss;
use App\Systems\Accounting\Filament\Pages\ProfitLoss;
use App\Systems\Accounting\Filament\Pages\SalesInvoices;
use App\Systems\Accounting\Filament\Widgets\ProfitTrend;
use App\Systems\Accounting\Models\OperatingExpense;
use App\Systems\Inventory\Models\Product;
use App\Systems\Inventory\Models\StockMovement;
use App\Systems\Sales\Models\Customer;
use App\Systems\Sales\Models\Invoice;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Accounting's profit and loss and its live list of Sales invoices, on a small set of known figures. */
class ProfitLossTest extends TestCase
{
    private string $a;

    private string $b;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->syncAll();
        [$this->a, $this->b] = DB::connection('hq')->table('locations')->where('location_type', 'branch')->orderBy('code')->limit(2)->pluck('id')->all();

        $customer = Customer::create(['name' => 'Walk-in']);
        $invoice = fn ($no, $branch, $status, $net, $paid, $day) => Invoice::create(['invoice_number' => $no, 'customer_id' => $customer->id,
            'location_ref' => $branch, 'status' => $status, 'net_total' => $net, 'paid_total' => $paid, 'issued_at' => $day]);
        $invoice('INV-1', $this->a, 'completed', 500, 500, '2026-12-03 09:00');
        $invoice('INV-2', $this->b, 'issued', 300, 100, '2026-12-10 12:00');
        $invoice('INV-3', $this->a, 'cancelled', 999, 0, '2026-12-05 09:00');
        $invoice('INV-4', $this->a, 'completed', 200, 200, '2026-11-20 09:00');
        $invoice('INV-5', $this->a, 'draft', 777, 0, null);

        $product = Product::where('sku', 'AM-NS60')->firstOrFail()->id;
        $move = fn ($branch, $type, $qty, $cost, $day, $source = null) => StockMovement::create(['location_ref' => $branch, 'product_id' => $product,
            'movement_type' => $type, 'quantity' => $qty, 'unit_cost' => $cost, 'source_ref' => $source ?? uniqid(), 'occurred_at' => $day]);
        $move($this->a, 'sale', -2, 150, '2026-12-03 09:00');
        $move($this->b, 'sale', -1, 120, '2026-12-10 12:00');
        $move($this->a, 'sale', -1, 400, '2026-12-05 09:00', 'INV-3');
        $move($this->a, 'return', 1, 400, '2027-01-06 09:00', 'INV-3');
        $move($this->a, 'sale', -1, 80, '2026-11-20 09:00');
        $move($this->a, 'receipt', 10, 100, '2026-12-01 09:00');

        $expense = fn ($branch, $category, $status, $amount, $day) => OperatingExpense::create(['category' => $category, 'location_ref' => $branch,
            'description' => $category, 'amount' => $amount, 'incurred_at' => $day, 'status' => $status]);
        $expense($this->a, 'rent', 'approved', 200, '2026-12-01');
        $expense($this->b, 'salary', 'approved', 100, '2026-12-14');
        $expense($this->a, 'utilities', 'submitted', 50, '2026-12-02');
        $expense($this->a, 'transport', 'approved', 70, '2026-11-30');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function signIn(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('accounting'));
        $this->actingAs($this->person('accounting', 'acc@test.my', ['name' => 'Acc', 'role' => 'accountant']), 'accounting');
    }

    public function test_figures_and_profit_and_loss_add_up(): void
    {
        $this->assertSame(800.0, Figures::run('sales', 'revenue', ['from' => '2026-12-01', 'to' => '2026-12-31'])['total']);
        $this->assertSame(420.0, Figures::run('inventory', 'cost_of_sales', ['from' => '2026-12-01', 'to' => '2026-12-31'])['total']);

        $dec = ProfitAndLoss::for('2026-12-01', '2026-12-31');
        $this->assertSame([800.0, 420.0, 380.0, 47.5, 300.0, 80.0, []],
            [$dec['revenue'], $dec['cost_of_sales'], $dec['gross_profit'], $dec['gross_margin'], $dec['running_costs'], $dec['net_profit'], $dec['missing']]);
        $this->assertSame(['Rent' => 200.0, 'Salary' => 100.0], $dec['expenses']);

        $branchA = ProfitAndLoss::for('2026-12-01', '2026-12-31', $this->a);
        $this->assertSame([500.0, 300.0, 200.0, 0.0], [$branchA['revenue'], $branchA['cost_of_sales'], $branchA['running_costs'], $branchA['net_profit']]);

        // Both days are included.
        $range = ProfitAndLoss::for('2026-11-20', '2026-12-03');
        $this->assertSame([700.0, 380.0, 270.0, 50.0], [$range['revenue'], $range['cost_of_sales'], $range['running_costs'], $range['net_profit']]);

        $trend = ProfitAndLoss::trend();
        $this->assertSame(['Jul 2026', 'Aug 2026', 'Sep 2026', 'Oct 2026', 'Nov 2026', 'Dec 2026'], $trend['labels']);
        $this->assertSame([0.0, 0.0, 0.0, 0.0, 50.0, 80.0], $trend['series']['Net profit']);
        $this->assertSame([0.0, 0.0, 0.0, 0.0, 200.0, 800.0], $trend['series']['Sales revenue']);
    }

    public function test_no_net_profit_when_a_system_does_not_answer(): void
    {
        config(['autobattery.pretend_offline' => ['inventory']]);
        $pl = ProfitAndLoss::for('2026-12-01', '2026-12-31');
        $this->assertSame(800.0, $pl['revenue']);
        $this->assertNull($pl['cost_of_sales']);
        $this->assertNull($pl['net_profit']);
        $this->assertArrayHasKey('inventory', $pl['missing']);
        $this->assertSame([null, null, null, null, null, null], ProfitAndLoss::trend()['series']['Net profit']);

        $this->signIn();
        $page = Livewire::test(ProfitLoss::class)->assertSee("Data can't be fetched", false)->assertSee('RM 800.00')
            ->assertSee('Not shown until every figure arrives')->assertDontSee('RM 80.00');
        config(['autobattery.pretend_offline' => []]);
        $page->call('tryAgain')->assertDontSee("Data can't be fetched", false)->assertSee('RM 80.00')->assertSee('47.5%');
    }

    public function test_profit_and_loss_page_filters(): void
    {
        $this->signIn();
        $this->get('/accounting/profit-loss')->assertOk()->assertSee('Profit &amp; loss', false)->assertSee('RM 80.00')->assertSee('Month by month');
        $page = Livewire::test(ProfitLoss::class)->assertSee('RM 800.00')->assertSee('Rent')->assertSee('Salary')->assertDontSee('Utilities');
        $page->set('branch', $this->a)->assertSee('RM 500.00')->assertDontSee('Salary');
        $page->set('branch', '')->set('month', '2026-11')->assertSee('RM 200.00')->assertSee('Transport')->assertSee('RM 50.00');
        $page->set('mode', 'dates')->set('from', '2026-12-03')->set('to', '2026-11-20')->assertSee('RM 700.00');
        $page->set('branch', 'not-a-branch')->assertSee('All branches')->assertSee('RM 700.00');
        Livewire::test(ProfitTrend::class, ['trend' => ProfitAndLoss::trend()])->assertSee('Sales against costs');
    }

    public function test_profit_and_loss_compares_with_the_same_days_before(): void
    {
        $this->signIn();
        // Today is 15 December: the running month is compared with 1-15 November, which had nothing.
        $page = Livewire::test(ProfitLoss::class)->assertViewHas('label', 'December 2026')->assertViewHas('beforeLabel', '1–15 Nov 2026')
            ->assertViewHas('before', fn ($b) => $b['revenue'] === 0.0)
            ->assertSee('RM 50.00 more is waiting for approval');
        $page->call('step', 1)->assertSet('month', '2026-12');
        $page->call('step', -1)->assertSet('month', '2026-11')->assertViewHas('beforeLabel', 'October 2026')->assertDontSee('waiting for approval');
        $page->set('mode', 'year')->assertViewHas('beforeLabel', '1 Jan – 15 Dec 2025')->assertViewHas('pl', fn ($pl) => $pl['net_profit'] === 130.0)
            ->assertViewHas('trend', fn ($t) => count($t['keys']) === 12);
        $page->call('openMonth', '2026-12')->assertSet('mode', 'month')->assertViewHas('pl', fn ($pl) => $pl['net_profit'] === 80.0);
        $page->set('mode', 'dates')->set('from', '2026-12-01')->set('to', '2026-12-10')->assertViewHas('beforeLabel', '21–30 Nov 2026');
        // Sales 800 -> batteries 420 -> rent 200 -> salary 100 -> 80 left: each cost bar starts where the last one ended.
        $page->call('openMonth', '2026-12')->assertViewHas('rows', fn ($rows) => array_column($rows, 'bar', 'name')['Salary'] === [10.0, 12.5]
            && array_column($rows, 'bar', 'name')['Net profit'] === [0.0, 10.0]);
        // A loss.
        OperatingExpense::create(['category' => 'other', 'location_ref' => $this->a, 'description' => 'x', 'amount' => 1000, 'incurred_at' => '2026-12-04', 'status' => 'approved']);
        $page->call('tryAgain')->assertSee('Net loss')->assertSee('−RM 920.00');
    }

    public function test_profit_and_loss_prints_what_was_chosen(): void
    {
        $this->get('/print/accounting/profit-loss')->assertForbidden();
        $this->signIn();
        $this->get('/accounting/profit-loss')->assertSee('/print/accounting/profit-loss?mode=month', false);
        $this->get('/print/accounting/profit-loss')->assertOk()->assertSee('December 2026')->assertSee('800.00')->assertSee('Net profit')
            ->assertSee('1 expense, RM 50.00')->assertSee('Print / Save as PDF');
        $this->get('/print/accounting/profit-loss?mode=month&month=2026-11&branch='.$this->a)->assertOk()->assertSee('November 2026')->assertSee('200.00')->assertDontSee('All branches');
        $this->get('/print/accounting/profit-loss?mode[]=x&branch=nope')->assertOk()->assertSee('All branches');
        config(['autobattery.pretend_offline' => ['sales']]);
        $this->get('/print/accounting/profit-loss')->assertOk()->assertSee('Sales did not answer');
    }

    public function test_figures_are_asked_over_the_network_when_sales_and_inventory_run_elsewhere(): void
    {
        config(['autobattery.systems' => ['accounting'], 'autobattery.urls.sales' => 'http://sales.test', 'autobattery.urls.inventory' => 'http://inventory.test']);
        Http::fake([
            'sales.test/link/sales/figures' => Http::response(['total' => 1000, 'by_month' => ['2026-12' => 1000]]),
            'inventory.test/link/inventory/figures' => Http::response(['total' => 600, 'by_month' => ['2026-12' => 600]]),
        ]);
        $pl = ProfitAndLoss::for('2026-12-01', '2026-12-31');
        $this->assertSame([1000.0, 600.0, 100.0], [$pl['revenue'], $pl['cost_of_sales'], $pl['net_profit']]);
        Http::assertSent(fn ($r) => $r['name'] === 'cost_of_sales' && $r['from'] === '2026-12-01' && $r['to'] === '2026-12-31');
    }

    public function test_sales_invoices_page_reads_sales_live(): void
    {
        $this->assertSame(['INV-2'], array_column(Tables::page('sales', 'invoices', '', 1, ['status' => 'issued'])['rows'], 0));
        $this->assertSame(4, Tables::page('sales', 'invoices', '', 1, ['status' => 'draft'])['total'], 'unknown filters are ignored');
        $totals = Figures::run('sales', 'invoice_totals', [])['statuses'];
        $this->assertSame(['count' => 1, 'total' => 300.0, 'paid' => 100.0, 'owed' => 200.0], $totals['issued']);
        $this->assertSame(0.0, $totals['cancelled']['owed']);

        $this->signIn();
        $this->get('/accounting/sales-invoices')->assertOk()->assertSee('INV-2');
        Livewire::test(SalesInvoices::class)->assertSee('INV-2')->assertDontSee('INV-1')->assertSee('RM 200.00')
            ->call('show', 'completed')->assertSee('INV-1')->assertSee('INV-4')->assertDontSee('INV-2')
            ->call('show', 'cancelled')->assertSee('INV-3')->assertDontSee('INV-4')
            ->call('show', 'all')->assertSee('INV-1')->assertSee('INV-2')->assertSee('INV-3')->assertDontSee('INV-5')
            ->set('search', 'INV-4')->assertSee('INV-4')->assertDontSee('INV-1');

        config(['autobattery.pretend_offline' => ['sales']]);
        $page = Livewire::test(SalesInvoices::class)->assertSee("Data can't be fetched", false)->assertDontSee('INV-2');
        config(['autobattery.pretend_offline' => []]);
        $page->call('$refresh')->assertSee('INV-2');
    }
}
