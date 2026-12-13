<?php

namespace Tests\Feature;

use App\Filament\Auth\Login;
use App\Filament\Pages\LiveData;
use App\Link\Tables;
use App\Models\Logins\HqUser;
use App\Support\Systems;
use App\Systems\Inventory\Models\Product;
use App\Systems\Inventory\Models\StockBalance;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Reading another system's tables live, and the two kinds of account: the system's own, and HQ's. */
class LiveDataTest extends TestCase
{
    private function panel(string $system): void
    {
        Filament::setCurrentPanel(Filament::getPanel($system));
    }

    private function signIn(string $system, string $email, string $password = 'secret123')
    {
        auth($system)->logout();
        app('auth')->forgetGuards();
        Cache::flush(); // the sign-in page allows five tries a minute
        $this->panel($system);

        return Livewire::test(Login::class)->fillForm(['email' => $email, 'password' => $password])->call('authenticate');
    }

    private function accounts(): void
    {
        HqUser::create(['name' => 'Aina', 'email' => 'aina@test.my', 'password' => 'secret123', 'role' => 'manager']);
        foreach (['procurement', 'inventory', 'sales', 'accounting'] as $system) {
            Systems::loginModel($system)::create(['name' => 'Own', 'email' => "own@$system.my", 'password' => 'secret123', 'role' => 'manager']);
        }
    }

    public function test_every_offered_table_opens_and_can_be_searched(): void
    {
        HqUser::create(['name' => 'HQ admin', 'email' => 'hq@gmail.com', 'password' => 'autobattery123', 'is_admin' => true, 'role' => 'admin']);
        $this->syncAll();
        $this->artisan('autobattery:demo', ['--days' => 21, '--branches' => 2])->assertSuccessful();

        foreach (Systems::ALL as $viewer) {
            $this->panel($viewer);
            $this->actingAs(Systems::loginModel($viewer)::where('email', 'hq@gmail.com')->firstOrFail(), $viewer);
            $this->get("/$viewer/live")->assertOk();
            foreach (array_keys(Tables::offeredTo($viewer)) as $table) {
                $this->assertStringStartsNotWith("$viewer.", $table);
                Livewire::test(LiveData::class)->set('table', $table)->assertSee('fetched at')->assertDontSee('be fetched')
                    ->set('search', 'a')->assertDontSee('be fetched')
                    ->set('search', 'no such thing')->assertSee('Nothing found');
            }
        }
        foreach (Tables::ALL as $system => $tables) {
            foreach (array_keys($tables) as $table) {
                $page = Tables::page($system, $table);
                $this->assertNotEmpty($page['rows'], "$system.$table");
                $this->assertCount(count($page['columns']), $page['rows'][0]);
                $this->assertStringNotContainsString('$2y$', json_encode($page), 'no password hashes');
            }
        }
    }

    public function test_live_table_says_when_data_cannot_be_fetched_and_recovers(): void
    {
        $this->accounts();
        $product = Product::where('sku', 'AM-NS60')->firstOrFail();
        StockBalance::create(['location_ref' => DB::connection('hq')->table('locations')->value('id'), 'product_id' => $product->id, 'on_hand' => 7]);
        $this->panel('sales');
        $this->actingAs(Systems::loginModel('sales')::firstOrFail(), 'sales');

        config(['autobattery.pretend_offline' => ['inventory']]);
        $page = Livewire::test(LiveData::class)->assertSet('table', 'inventory.stock')->assertSee("Data can't be fetched", false)->assertDontSee('AM-NS60');
        config(['autobattery.pretend_offline' => []]);
        $page->call('$refresh')->assertDontSee("Data can't be fetched", false)->assertSee('AM-NS60');

        // A table this system is not offered is refused, even if the browser asks for it.
        Livewire::test(LiveData::class)->set('table', 'accounting.bills')->assertForbidden();
    }

    public function test_live_table_is_asked_over_the_network_when_the_owner_runs_elsewhere(): void
    {
        $this->accounts();
        config(['autobattery.systems' => ['sales'], 'autobattery.urls.inventory' => 'http://inventory.test:8000']);
        Http::fake(['inventory.test:8000/link/inventory/table' => Http::response(
            ['columns' => ['SKU'], 'rows' => [['FROM-NETWORK']], 'total' => 1, 'page' => 1, 'pages' => 1])]);
        $this->panel('sales');
        $this->actingAs(Systems::loginModel('sales')::firstOrFail(), 'sales');
        Livewire::test(LiveData::class)->assertSee('FROM-NETWORK')->assertSee('http://inventory.test:8000');
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer test-token') && $r['name'] === 'stock');
    }

    public function test_hq_account_needs_hq_and_own_account_does_not(): void
    {
        $this->accounts();
        foreach (['procurement', 'inventory', 'sales', 'accounting'] as $system) {
            // Not copied here yet: HQ is asked, and the account is copied while signing in.
            $this->signIn($system, 'aina@test.my')->assertHasNoErrors();
            $this->assertTrue(auth($system)->check(), "$system HQ account");
            $this->signIn($system, 'aina@test.my', 'wrong')->assertHasErrors(['data.email']);

            config(['autobattery.pretend_offline' => ['hq']]);
            $this->signIn($system, 'aina@test.my')->assertHasErrors(['data.email'])->assertSee("HQ can't be reached");
            $this->assertFalse(auth($system)->check());
            $this->signIn($system, "own@$system.my")->assertHasNoErrors();
            $this->assertTrue(auth($system)->check(), "$system own account without HQ");
            config(['autobattery.pretend_offline' => []]);
        }

        // Switched off at HQ: refused at once, before any sync.
        HqUser::where('email', 'aina@test.my')->update(['active' => false]);
        $this->signIn('sales', 'aina@test.my')->assertHasErrors(['data.email'])->assertDontSee("HQ can't be reached");
    }

    public function test_example_business_loads_from_the_sql_files(): void
    {
        foreach (Systems::ALL as $system) {
            foreach (['locations', 'products', 'warranties'] as $table) {
                if (DB::connection($system)->getSchemaBuilder()->hasTable($table)) {
                    DB::connection($system)->table($table)->delete();
                }
            }
        }
        $this->artisan('autobattery:install', ['--demo' => true])->assertSuccessful();
        $this->assertGreaterThan(1000, DB::connection('sales')->table('invoices')->count());
        $this->assertTrue(DB::connection('procurement')->table('suppliers')->where('name', 'Johor Power Parts Sdn Bhd')->exists());
        foreach (['procurement', 'inventory', 'sales', 'accounting'] as $system) {
            $this->assertNull(Systems::loginModel($system)::where('email', "$system@gmail.com")->sole()->staff_uuid);
            $this->assertNotNull(Systems::loginModel($system)::where('email', "$system.hq@gmail.com")->sole()->staff_uuid);
        }
        $this->artisan('autobattery:install', ['--demo' => true])->assertFailed();
        $this->artisan('autobattery:check')->assertSuccessful();
    }
}
