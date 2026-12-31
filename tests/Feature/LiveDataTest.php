<?php

namespace Tests\Feature;

use App\Filament\Auth\Login;
use App\Filament\Pages\LiveData;
use App\Link\Link;
use App\Link\StaffLogins;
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
    }

    public function test_every_offered_table_opens_and_can_be_searched(): void
    {
        HqUser::create(['name' => 'HQ admin', 'email' => 'hq@gmail.com', 'password' => 'autobattery123', 'is_admin' => true, 'role' => 'admin']);
        $this->syncAll();
        $this->artisan('autobattery:demo', ['--days' => 21, '--branches' => 2])->assertSuccessful();

        foreach (Systems::ALL as $viewer) {
            $this->panel($viewer);
            $this->actingAs($this->person($viewer, 'hq@gmail.com'), $viewer);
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
        $this->actingAs($this->person('sales', 'aina@test.my'), 'sales');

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
        $this->actingAs($this->person('sales', 'aina@test.my'), 'sales');
        Livewire::test(LiveData::class)->assertSee('FROM-NETWORK')->assertSee('http://inventory.test:8000');
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer test-token') && $r['name'] === 'stock');
    }

    public function test_only_hq_has_users_and_checks_every_sign_in(): void
    {
        $this->accounts();
        foreach (['procurement', 'inventory', 'sales', 'accounting'] as $system) {
            $schema = DB::connection($system)->getSchemaBuilder();
            foreach (['users', 'link_references', 'link_cursors'] as $copy) {
                $this->assertFalse($schema->hasTable($copy), "$system has no $copy");
            }
            $this->signIn($system, 'aina@test.my', 'wrong')->assertHasErrors(['data.email']);
            $this->signIn($system, 'aina@test.my')->assertHasNoErrors();
            $this->assertSame([HqUser::sole()->id, 'Aina'], [auth($system)->id(), auth($system)->user()->name], "$system: HQ's number and name");
            $this->assertStringNotContainsString('$2y$', json_encode(session()->all()), 'no password in the session');

            // HQ goes off: the person signed in goes on working, nobody else gets in.
            config(['autobattery.pretend_offline' => ['hq']]);
            auth($system)->forgetUser();
            $this->travel(StaffLogins::CHECK_EVERY + 1)->seconds();
            $this->assertSame('Aina', auth($system)->user()?->name);
            $this->signIn($system, 'aina@test.my')->assertHasErrors(['data.email'])->assertSee("HQ can't be reached");
            config(['autobattery.pretend_offline' => []]);
        }
    }

    public function test_switched_off_at_hq_is_signed_out_elsewhere(): void
    {
        $this->accounts();
        $this->signIn('sales', 'aina@test.my')->assertHasNoErrors();
        HqUser::where('email', 'aina@test.my')->update(['active' => false]);
        auth('sales')->forgetUser();
        $this->assertNotNull(auth('sales')->user(), 'asked every five minutes');
        auth('sales')->forgetUser();
        $this->travel(StaffLogins::CHECK_EVERY + 1)->seconds();
        $this->assertNull(auth('sales')->user());
        $this->signIn('sales', 'aina@test.my')->assertHasErrors(['data.email'])->assertDontSee("HQ can't be reached");
    }

    public function test_the_api_never_gives_a_password(): void
    {
        $this->accounts();
        $hash = HqUser::sole()->password;
        foreach (['feed.staff' => [], 'staff' => ['id' => HqUser::sole()->id], 'login' => ['email' => 'aina@test.my', 'password' => 'secret123']] as $action => $data) {
            $answer = json_encode(Link::call('hq', $action, $data));
            $this->assertStringContainsString('Aina', $answer);
            $this->assertStringNotContainsString(trim(json_encode($hash), '"'), $answer);
        }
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
        $this->assertSame(1, DB::connection('hq')->table('users')->where('email', 'sales@gmail.com')->count());
        $this->artisan('autobattery:install', ['--demo' => true])->assertFailed();
        $this->artisan('autobattery:check')->assertSuccessful();
    }

    public function test_systems_are_asked_on_their_own_port_when_it_is_open(): void
    {
        $door = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($door, false), ':'), 1);
        config(['autobattery.systems' => ['sales'], 'autobattery.urls.inventory' => 'http://127.0.0.1:'.($port - Link::DOOR)]);
        Http::fake(['*' => Http::response(['ok' => true])]);
        Link::call('inventory', 'ping');
        Http::assertSent(fn ($r) => $r->url() === "http://127.0.0.1:$port/link/inventory/ping");
        fclose($door);

        // Closed (Docker, or only "artisan serve"): the normal address.
        $this->travel(61)->seconds();
        Link::call('inventory', 'ping');
        Http::assertSent(fn ($r) => $r->url() === 'http://127.0.0.1:'.($port - Link::DOOR).'/link/inventory/ping');
    }
}
