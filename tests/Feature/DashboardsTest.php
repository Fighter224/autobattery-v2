<?php

namespace Tests\Feature;

use App\Filament\Widgets\Attention;
use App\Filament\Widgets\ReportChart;
use App\Filament\Widgets\SystemStats;
use App\Link\Reports;
use App\Models\Logins\HqUser;
use App\Support\Systems;
use App\Systems\Sales\Models\Invoice;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\TestCase;

/** The demo business is made through the real actions, and every chart and dashboard list shows it. */
class DashboardsTest extends TestCase
{
    public function test_demo_business_fills_every_dashboard(): void
    {
        HqUser::create(['name' => 'HQ admin', 'email' => 'hq@gmail.com', 'password' => 'autobattery123', 'is_admin' => true, 'role' => 'admin']);
        $this->syncAll();
        $this->artisan('autobattery:demo', ['--days' => 21, '--branches' => 2])->assertSuccessful();
        $this->assertGreaterThan(20, Invoice::count());

        foreach (Reports::ALL as $system => $names) {
            foreach ($names as $name) {
                $report = Reports::run($system, $name);
                $this->assertNotEmpty($report['labels'], "$system/$name labels");
                foreach ($report['series'] as $values) {
                    $this->assertCount(count($report['labels']), $values, "$system/$name values");
                }
                Livewire::test(ReportChart::class, ['system' => $system, 'report' => $name, 'title' => "Chart $name"])->assertSee("Chart $name");
            }
        }
        $this->assertGreaterThan(0, array_sum(Reports::run('sales', 'sales_by_day')['series']['Sales (RM)']));

        foreach (['procurement', 'inventory', 'sales', 'accounting'] as $system) {
            Filament::setCurrentPanel(Filament::getPanel($system));
            $this->actingAs(Systems::loginModel($system)::where('email', 'hq@gmail.com')->firstOrFail(), $system);
            Livewire::test(SystemStats::class)->assertOk();
            Livewire::test(Attention::class)->assertOk();
            $this->get("/$system")->assertOk();
        }
        $this->get('/hq')->assertRedirect();
    }
}
