<?php

namespace Tests\Feature;

use App\Backup\Backup;
use App\Backup\BackupFailed;
use App\Backup\Schedule;
use App\Backup\Shelf;
use App\Filament\Pages\BackupRecovery;
use App\Models\Logins\HqUser;
use App\Support\Systems;
use App\Systems\Accounting\Models\OperatingExpense;
use App\Systems\Hq\Models\Location;
use App\Systems\Inventory\Models\Product;
use App\Systems\Procurement\Models\Supplier;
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
        $this->actingAs($this->person($system, "$role@$system.my", ['name' => "The $role", 'role' => $role]), $system);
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
                if (! in_array($table, ['migrations'], true) && ! str_starts_with($table, 'sqlite_')) {
                    // Sync refreshes these dates after a restore.
                    $rows[$table] = $db->table($table)->get()->map(fn ($r) => collect((array) $r)->except(['synced_at', 'updated_at'])->all())->sortBy(fn ($r) => json_encode($r))->values()->all();
                }
            }

            return $rows;
        };
        foreach (Systems::ALL as $system) {
            $before = $contents($system);
            $info = Backup::make($system, 'Test');
            ['hq' => Location::class, 'procurement' => Supplier::class, 'inventory' => Product::class, 'sales' => Customer::class, 'accounting' => OperatingExpense::class][$system]::query()
                ->first()->update([$system === 'accounting' ? 'description' : 'name' => 'Spoiled']);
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

    public function test_hq_backs_up_all_and_keeps_the_days_set(): void
    {
        $this->openAs('hq');
        Livewire::test(BackupRecovery::class)->callAction('backUpAll')->assertNotified('5 of 5 systems backed up')->assertSee('Accounting');
        foreach (Systems::ALL as $system) {
            $this->assertSame('all systems', Shelf::hq()->list($system)[0]['kind']);
        }
        Schedule::save(['times' => ['13:00'], 'keep_days' => 3], [], 'Test');
        foreach (range(1, 9) as $n) {
            $this->travelTo(now()->addDay()->startOfSecond());
            Backup::make('sales', "Test $n");
        }
        // Every backup from the last 3 days, and the newest one of all systems together, even though it is older.
        $kept = collect(Shelf::hq()->list('sales'));
        $this->assertSame(['Test 9', 'Test 8', 'Test 7', 'Test 6'], $kept->where('kind', 'manual')->pluck('by')->all());
        $this->assertSame(1, $kept->where('kind', 'all systems')->count());
        // A computer keeps its newest seven copies.
        $this->assertCount(7, Shelf::local()->list('sales'));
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
            ->assertSee('Never backed up')->assertSee('Missed')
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
        $this->travelTo('2026-12-22 08:00:00');
        $this->artisan('autobattery:backup', ['--if-due' => true])->assertSuccessful();
        $this->artisan('autobattery:backup', ['--if-due' => true])->assertSuccessful();
        $this->assertCount(1, Shelf::hq()->list('sales'));
        $this->travel(25)->hours();
        $this->artisan('autobattery:backup', ['--if-due' => true])->assertSuccessful();
        $this->assertCount(2, Shelf::hq()->list('sales'));
    }

    public function test_backups_at_the_times_set_and_one_catch_up_after_being_off(): void
    {
        $this->travelTo('2026-12-20 08:00:00');
        Schedule::save(['times' => ['13:00', '09:00'], 'keep_days' => 7], [], 'Test');
        $this->syncAll();
        $this->assertTrue(Backup::due('sales'), 'never backed up');
        Backup::make('sales', 'Test');
        $this->assertFalse(Backup::due('sales'), 'yesterday 13:00 is covered');
        $this->travelTo('2026-12-20 08:59:00');
        $this->assertFalse(Backup::due('sales'));
        $this->travelTo('2026-12-20 09:00:00');
        $this->assertTrue(Backup::due('sales'));
        Backup::make('sales', 'Test');
        $this->assertFalse(Backup::due('sales'));

        // The laptop was off for four backup times: one backup when it is back on, then the next time.
        $this->travelTo('2026-12-22 10:30:00');
        $this->assertTrue(Backup::due('sales'));
        Backup::make('sales', 'Test');
        $this->assertFalse(Backup::due('sales'));
        $this->travelTo('2026-12-22 12:59:00');
        $this->assertFalse(Backup::due('sales'));
        $this->travelTo('2026-12-22 13:00:00');
        $this->assertTrue(Backup::due('sales'));
        $this->assertSame('2026-12-22 09:00', Schedule::lastSlot(['09:00', '13:00'], now()->subMinute())->format('Y-m-d H:i'));
        $this->assertSame('2026-12-21 13:00', Schedule::lastSlot(['09:00', '13:00'], now()->setTime(8, 0))->format('Y-m-d H:i'));
        $this->assertSame('2026-12-23 09:00', Schedule::nextSlot(['09:00', '13:00'])->format('Y-m-d H:i'));

        // The scheduled command: when HQ can't be reached, it tries again after ten minutes, not every minute.
        config(['autobattery.pretend_offline' => ['hq']]);
        $copies = fn () => count(Shelf::local()->list('sales'));
        $this->artisan('autobattery:backup', ['--if-due' => true])->assertFailed();
        $before = $copies();
        $this->travelTo('2026-12-22 13:05:00');
        $this->artisan('autobattery:backup', ['--if-due' => true])->assertSuccessful();
        $this->assertSame($before, $copies());
        $this->travelTo('2026-12-22 13:11:00');
        config(['autobattery.pretend_offline' => []]);
        $this->artisan('autobattery:backup', ['--if-due' => true])->assertSuccessful();
        $this->assertFalse(Backup::due('sales'));
    }

    public function test_once_a_day_while_hq_cannot_give_the_schedule(): void
    {
        config(['autobattery.pretend_offline' => ['hq']]);
        $this->assertNull(Schedule::of('sales'));
        rescue(fn () => Backup::make('sales', 'Test'), report: false);
        $this->assertTrue(Backup::due('sales'), 'it never reached HQ');
        config(['autobattery.pretend_offline' => []]);
        Backup::make('sales', 'Test');
        config(['autobattery.pretend_offline' => ['hq']]);
        $this->travel(23)->hours();
        $this->assertFalse(Backup::due('sales'));
        $this->travel(2)->hours();
        $this->assertTrue(Backup::due('sales'));
    }

    public function test_schedule_is_shared_with_each_system(): void
    {
        Schedule::save(['times' => ['09:00'], 'keep_days' => 10], ['sales' => ['times' => ['21:30', '08:15'], 'keep_days' => 30]], 'Test');
        $this->syncAll();
        $this->assertSame(['times' => ['08:15', '21:30'], 'keep_days' => 30, 'own' => true], Schedule::of('sales'));
        $this->assertSame(['times' => ['09:00'], 'keep_days' => 10, 'own' => false], Schedule::of('inventory'));
        $this->assertSame(['times' => ['09:00'], 'keep_days' => 10, 'own' => false], Schedule::of('hq'));

        // Changed at HQ: seen the next time it is asked.
        Schedule::save(['times' => ['07:00', '19:00'], 'keep_days' => 5], [], 'Test');
        $this->syncAll();
        $this->assertSame(['times' => ['07:00', '19:00'], 'keep_days' => 5, 'own' => false], Schedule::of('sales'));

        foreach ([[[], 7], [['09:00', '09:00'], 7], [['09:00'], 0], [['09:00'], 91], [['1', '2', '3', '4', '5'], 7], [['25:00'], 7]] as [$times, $days]) {
            try {
                Schedule::save(['times' => $times, 'keep_days' => $days], [], 'Test');
                $this->fail('saved '.json_encode($times)." for $days days");
            } catch (\InvalidArgumentException) {
                $this->assertSame(['07:00', '19:00'], Schedule::atHq('sales')['times']);
            }
        }
    }

    public function test_hq_sets_the_schedule_and_the_others_see_it(): void
    {
        $this->travelTo('2026-12-22 15:00:00');
        $this->openAs('hq');
        Backup::make('inventory', 'Test');
        $this->travelTo('2026-12-22 15:30:00');
        Livewire::test(BackupRecovery::class)->assertSee('Backup schedule')->assertSee('Space used at HQ')
            ->assertSee('Daily at 13:00 (every system), kept 7 days')->assertSee('tomorrow, 13:00')->assertSee('Missed')
            ->callAction('schedule', data: ['all_count' => 2, 'all_time_1' => '13:00', 'all_time_2' => '13:00', 'all_keep_days' => 7])
            ->assertHasActionErrors(['all_time_2']);
        $this->assertSame(['13:00'], Schedule::atHq('inventory')['times']);
        Livewire::test(BackupRecovery::class)->callAction('schedule', data: ['all_count' => 2, 'all_time_1' => '13:00', 'all_time_2' => '09:00', 'all_keep_days' => 14,
            'own_sales' => true, 'sales_count' => 1, 'sales_time_1' => '18:00', 'sales_keep_days' => 30])
            ->assertHasNoActionErrors()->assertNotified('Backup schedule saved');
        $this->assertSame(['times' => ['09:00', '13:00'], 'keep_days' => 14, 'own' => false], Schedule::atHq('inventory'));
        $this->assertSame(['times' => ['18:00'], 'keep_days' => 30, 'own' => true], Schedule::atHq('sales'));
        Livewire::test(BackupRecovery::class)->assertSee('Daily at 09:00 and 13:00 (every system), kept 14 days')->assertSee('Daily at 18:00, kept 30 days')
            ->assertSee('today, 18:00');

        $this->syncAll();
        $this->flushSession();
        $this->openAs('inventory');
        Livewire::test(BackupRecovery::class)->assertSee('Backed up daily at 09:00 and 13:00 — set by HQ. HQ keeps each backup for 14 days.')
            ->assertDontSee('Change schedule');
    }
}
