<?php

namespace Tests\Feature;

use App\Backup\Backup;
use App\Backup\BackupFailed;
use App\Backup\Shelf;
use App\Filament\Pages\BackupRecovery;
use App\Models\Logins\HqUser;
use App\Support\Systems;
use App\Systems\Inventory\Models\Product;
use App\Systems\Sales\Models\Customer;
use App\Systems\Sales\Models\Vehicle;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

/** Backups are kept at HQ as files; each system restores its own data. */
class BackupTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        // Never touch real backups: each test has its own storage folder.
        $this->storage = sys_get_temp_dir().'/autobattery-test-'.uniqid();
        File::ensureDirectoryExists($this->storage.'/framework/views');
        $this->app->useStoragePath($this->storage);
        config(['view.compiled' => $this->storage.'/framework/views']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function openAs(string $system, string $role = 'admin'): void
    {
        Filament::setCurrentPanel(Filament::getPanel($system));
        $this->actingAs(Systems::loginModel($system)::firstOrCreate(['email' => "$role@$system.my"], ['name' => "The $role", 'password' => 'secret123', 'role' => $role]), $system);
    }

    public function test_back_up_then_restore_from_hq_and_undo(): void
    {
        $this->openAs('sales');
        $ali = Customer::create(['name' => 'Ali']);
        Vehicle::create(['customer_id' => $ali->id, 'plate_number' => 'JQK 1', 'car_brand' => 'Perodua', 'car_model' => 'Myvi']);
        Livewire::test(BackupRecovery::class)->callAction('backUp')->assertNotified('Backed up to HQ')->assertSee('The admin');
        $backup = Shelf::hq()->list('sales')[0];

        $ali->update(['name' => 'Changed']);
        Customer::create(['name' => 'After the backup']);
        $products = Product::count();
        Livewire::test(BackupRecovery::class)->callAction('restore', arguments: ['id' => $backup['id'], 'here' => false])->assertNotified('Backup restored');
        $this->assertSame(['Ali'], Customer::pluck('name')->all());
        $this->assertSame('JQK 1', Vehicle::sole()->plate_number);
        $this->assertSame([], DB::connection('sales')->select('pragma foreign_key_check'));
        $this->assertSame($products, Product::count(), 'other systems are not touched');

        // Undo: the data from just before the restore was kept on this computer.
        $before = collect(Shelf::local()->list('sales'))->firstWhere('kind', 'before restore');
        Livewire::test(BackupRecovery::class)->callAction('restore', arguments: ['id' => $before['id'], 'here' => true])->assertNotified('Backup restored');
        $this->assertEqualsCanonicalizing(['Changed', 'After the backup'], Customer::pluck('name')->all());
    }

    public function test_every_system_gets_back_exactly_what_was_backed_up(): void
    {
        HqUser::create(['name' => 'HQ admin', 'email' => 'hq@gmail.com', 'password' => 'autobattery123', 'is_admin' => true, 'role' => 'admin']);
        $this->syncAll();
        $this->artisan('autobattery:demo', ['--days' => 14, '--branches' => 2])->assertSuccessful();
        $contents = function (string $system) {
            $db = DB::connection($system);
            $rows = [];
            foreach (array_column($db->getSchemaBuilder()->getTables(), 'name') as $table) {
                if (! in_array($table, ['link_cursors', 'migrations'], true) && ! str_starts_with($table, 'sqlite_')) {
                    // Sync refreshes these dates after a restore.
                    $rows[$table] = $db->table($table)->get()->map(fn ($r) => collect((array) $r)->except(['synced_at', 'updated_at'])->all())->sortBy(fn ($r) => json_encode($r))->values()->all();
                }
            }

            return $rows;
        };
        foreach (Systems::ALL as $system) {
            $before = $contents($system);
            $info = Backup::make($system, 'Test');
            DB::connection($system)->table('users')->update(['name' => 'Spoiled']);
            Backup::restore($system, $info['id'], false, 'Test');
            $this->assertEquals($before, $contents($system), $system);
        }
    }

    public function test_hq_off_keeps_a_copy_here_and_can_still_restore_it(): void
    {
        $this->openAs('sales');
        Customer::create(['name' => 'Ali']);
        config(['autobattery.pretend_offline' => ['hq']]);
        Livewire::test(BackupRecovery::class)->assertSee("HQ can't be reached", false)->callAction('backUp')->assertNotified("HQ can't be reached");
        $this->assertSame([], Shelf::hq()->list('sales'));
        $this->assertTrue(Backup::due('sales'), 'the daily backup tries again');

        Customer::create(['name' => 'Later']);
        Livewire::test(BackupRecovery::class)->callAction('restore', arguments: ['id' => Shelf::local()->list('sales')[0]['id'], 'here' => true])->assertNotified('Backup restored');
        $this->assertSame(['Ali'], Customer::pluck('name')->all());
    }

    public function test_damaged_or_mismatched_backups_change_nothing(): void
    {
        Customer::create(['name' => 'Ali']);
        $info = Backup::make('sales', 'Test');
        $wrongSystem = Shelf::hq()->put('sales', Backup::snapshot('inventory'), []);
        $file = $this->storage."/app/private/backups/sales/{$info['id']}.sqlite.gz";
        File::put($file, substr(File::get($file), 0, -200));
        Customer::create(['name' => 'Mei']);
        foreach ([$info['id'], $wrongSystem['id'], '../hq/x', ''] as $id) {
            try {
                Backup::restore('sales', $id, false, 'Test');
                $this->fail("restored $id");
            } catch (BackupFailed) {
                $this->assertSame(2, Customer::count());
            }
        }
    }

    public function test_hq_backs_up_all_and_keeps_seven(): void
    {
        $this->openAs('hq');
        Livewire::test(BackupRecovery::class)->callAction('backUpAll')->assertNotified('5 of 5 systems backed up')->assertSee('Accounting');
        foreach (Systems::ALL as $system) {
            $this->assertSame('all systems', Shelf::hq()->list($system)[0]['kind']);
        }
        foreach (range(1, 9) as $n) {
            $this->travel(1)->minutes();
            Backup::make('sales', "Test $n");
        }
        $kept = collect(Shelf::hq()->list('sales'));
        $this->assertSame('Test 9', $kept->first()['by']);
        $this->assertSame([7, 1], [$kept->where('kind', 'manual')->count(), $kept->where('kind', 'all systems')->count()]);
        Livewire::test(BackupRecovery::class)->callAction('downloadAll')->assertFileDownloaded();

        config(['autobattery.pretend_offline' => ['inventory']]);
        Livewire::test(BackupRecovery::class)->callAction('backUpAll')->assertNotified('4 of 5 systems backed up');
    }

    public function test_upload_a_file_when_hq_is_off(): void
    {
        $this->openAs('sales');
        Customer::create(['name' => 'Ali']);
        $info = Backup::make('sales', 'Test');
        $gz = Shelf::hq()->get('sales', $info['id'])['gz'];
        Livewire::test(BackupRecovery::class)->callAction('download', arguments: ['id' => $info['id'], 'here' => false, 'system' => 'inventory'])
            ->assertFileDownloaded("autobattery-sales-{$info['id']}.sqlite.gz", $gz);
        Customer::create(['name' => 'Later']);
        config(['autobattery.pretend_offline' => ['hq']]);

        $upload = fn (string $content) => Livewire::test(BackupRecovery::class)
            ->callAction('upload', ['file' => UploadedFile::fake()->createWithContent('backup.sqlite.gz', $content)]);
        foreach (['not a backup', gzencode('not a database'), Backup::snapshot('inventory')] as $wrong) {
            $upload($wrong)->assertNotified('Not done');
            $this->assertSame(2, Customer::count());
        }
        $upload($gz)->assertNotified('Backup restored');
        $this->assertSame(['Ali'], Customer::pluck('name')->all());
        $this->assertSame('before restore', Shelf::local()->list('sales')[0]['kind']);
    }

    public function test_hq_lists_every_file_by_date_and_warns_about_old_ones(): void
    {
        $this->openAs('hq');
        $this->travelTo('2026-12-10 09:00:00');
        $sales = Backup::make('sales', 'Sales person');
        $this->travelTo('2026-12-13 10:00:00');
        Backup::make('inventory', 'Inventory person');
        Livewire::test(BackupRecovery::class)->assertSeeInOrder(['All backup files', '13 Dec 2026, 10:00:00', '10 Dec 2026, 09:00:00'])
            ->assertSee('Never backed up')->assertSee('No backup in the last 2 days')
            ->set('onlySystem', 'sales')->assertSee('Sales person')->assertDontSee('Inventory person')
            ->set('onlyDate', '2026-12-13')->assertSee('No backup matches')
            ->set('onlySystem', '')->assertSee('Inventory person')
            ->callAction('download', arguments: ['id' => $sales['id'], 'system' => 'sales'])->assertFileDownloaded("autobattery-sales-{$sales['id']}.sqlite.gz");
    }

    public function test_only_admins_and_only_with_the_token(): void
    {
        $this->openAs('sales', 'manager');
        $this->get('/sales/backup')->assertForbidden();
        $this->flushSession();
        $this->openAs('sales');
        $this->get('/sales/backup')->assertOk();

        $this->postJson('/link/hq/backup.list', ['system' => 'sales'])->assertUnauthorized();
        $this->withToken('test-token')->postJson('/link/hq/backup.list', ['system' => 'sales'])->assertOk();
        $this->withToken('test-token')->postJson('/link/hq/backup.list', ['system' => 'hq'])->assertUnprocessable();
        $this->withToken('test-token')->postJson('/link/hq/backup.make')->assertUnprocessable();
    }

    public function test_daily_backup_runs_once_a_day(): void
    {
        $this->artisan('autobattery:backup', ['--if-due' => true])->assertSuccessful();
        $this->artisan('autobattery:backup', ['--if-due' => true])->assertSuccessful();
        $this->assertCount(1, Shelf::hq()->list('sales'));
        $this->travel(25)->hours();
        $this->artisan('autobattery:backup', ['--if-due' => true])->assertSuccessful();
        $this->assertCount(2, Shelf::hq()->list('sales'));
    }
}
