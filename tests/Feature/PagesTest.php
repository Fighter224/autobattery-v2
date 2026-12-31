<?php

namespace Tests\Feature;

use App\Filament\ListTabs;
use App\Models\Logins;
use App\Support\Systems;
use App\Systems\Inventory\Filament\Resources\StockBalances\Pages\ListStockBalances;
use App\Systems\Inventory\Models\Product;
use App\Systems\Inventory\Models\StockBalance;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** Every screen of every system opens for an admin. */
class PagesTest extends TestCase
{
    public function test_every_page_opens(): void
    {
        $this->syncAll();
        $models = ['hq' => Logins\HqUser::class, 'procurement' => Logins\ProcurementUser::class, 'inventory' => Logins\InventoryUser::class,
            'sales' => Logins\SalesUser::class, 'accounting' => Logins\AccountingUser::class];

        $admin = Logins\HqUser::create(['name' => 'Admin', 'email' => 'admin@test.my', 'password' => 'secret123', 'is_admin' => true, 'role' => 'admin']);
        foreach (Systems::ALL as $system) {
            $user = $system === 'hq' ? $admin : $models[$system]::byEmail('admin@test.my');
            $panel = Filament::getPanel($system);
            $urls = [url("/$system")];
            foreach ($panel->getResources() as $resource) {
                $urls[] = $resource::getUrl('index', panel: $system);
            }
            foreach ($urls as $url) {
                $this->actingAs($user, $system)->get($url)->assertOk();
            }
        }
    }

    /** Every tab of every list opens, and its number is the number of rows it shows. */
    public function test_every_tab_counts_what_it_shows(): void
    {
        Logins\HqUser::create(['name' => 'Aina', 'email' => 'aina@test.my', 'password' => 'secret123', 'is_admin' => true, 'role' => 'admin']);
        $this->syncAll();
        $this->artisan('autobattery:demo', ['--days' => 5, '--branches' => 2])->assertSuccessful();
        $checked = 0;
        foreach (Systems::ALL as $system) {
            $user = $this->person($system, 'aina@test.my');
            Filament::setCurrentPanel(Filament::getPanel($system));
            $this->actingAs($user, $system);
            foreach (Filament::getPanel($system)->getResources() as $resource) {
                $page = $resource::getPages()['index']->getPage();
                if (! in_array(ListTabs::class, class_uses_recursive($page), true)) {
                    continue;
                }
                foreach (array_keys(Livewire::test($page)->instance()->getCachedTabs()) as $tab) {
                    $list = Livewire::test($page)->set('activeTab', $tab);
                    $this->assertSame($list->instance()->getFilteredTableQuery()->count(), (int) $list->instance()->getCachedTabs()[$tab]->getBadge(), "$page $tab");
                    $checked++;
                }
            }
        }
        $this->assertGreaterThan(60, $checked);
    }

    public function test_tab_numbers_follow_the_chosen_location(): void
    {
        $this->syncAll();
        $product = Product::firstOrFail()->id;
        [$a, $b] = DB::connection('hq')->table('locations')->where('location_type', 'branch')->orderBy('code')->limit(2)->pluck('id')->all();
        StockBalance::create(['location_ref' => $a, 'product_id' => $product, 'on_hand' => 1, 'reorder_level' => 5]);
        StockBalance::create(['location_ref' => $b, 'product_id' => $product, 'on_hand' => 0, 'reorder_level' => 5]);
        Logins\HqUser::create(['name' => 'Admin', 'email' => 'admin@test.my', 'password' => 'secret123', 'is_admin' => true, 'role' => 'admin']);
        $user = Logins\InventoryUser::byEmail('admin@test.my');
        Filament::setCurrentPanel(Filament::getPanel('inventory'));
        $this->actingAs($user, 'inventory');
        $numbers = fn ($page) => array_map(fn ($tab) => (int) $tab->getBadge(), $page->instance()->getCachedTabs());

        $page = Livewire::test(ListStockBalances::class);
        $this->assertSame(['all' => 2, 'low' => 2, 'none' => 1], $numbers($page));
        $this->assertSame(['all' => 1, 'low' => 1, 'none' => 0], $numbers($page->filterTable('location_ref', $a)));
    }
}
