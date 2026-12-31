<?php

namespace Tests\Feature;

use App\Backup\Backup;
use App\Backup\BackupFailed;
use App\Backup\Rebuild;
use App\Backup\Shelf;
use App\Filament\Pages\BackupRecovery;
use App\Models\Logins\HqUser;
use App\Support\Systems;
use App\Systems\Sales\Models\Customer;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\TestCase;

/** Lost tables and lost databases are made again and filled from a backup. */
class RecoverTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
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

    private function lose(string $system, string ...$tables): void
    {
        DB::connection($system)->getSchemaBuilder()->withoutForeignKeyConstraints(fn () => array_map(fn ($t) => DB::connection($system)->statement("drop table \"$t\""), $tables));
    }

    /** Every row of every business table. */
    private function rows(string $system): array
    {
        return collect(Rebuild::TABLES[$system])->mapWithKeys(fn ($t) => [$t => DB::connection($system)->table($t)->get()
            ->map(fn ($r) => json_encode($r))->sort()->values()->all()])->all();
    }

    private function triggers(string $system): array
    {
        return collect(DB::connection($system)->select("select name from sqlite_master where type = 'trigger' order by name"))->pluck('name')->all();
    }

    private function demo(): void
    {
        HqUser::create(['name' => 'HQ admin', 'email' => 'hq@gmail.com', 'password' => 'autobattery123', 'is_admin' => true, 'role' => 'admin']);
        $this->artisan('autobattery:demo', ['--days' => 14, '--branches' => 2])->assertSuccessful();
        $this->syncAll();
    }

    public function test_the_list_of_tables_is_what_the_migrations_make(): void
    {
        foreach (Systems::ALL as $system) {
            $helpers = ['migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions', 'password_reset_tokens'];
            $this->assertEqualsCanonicalizing(Rebuild::TABLES[$system], array_values(array_diff(Rebuild::tables($system), $helpers)), $system);
            $this->assertSame([], Rebuild::missing($system));
            $this->assertSame([], Rebuild::missingHelpers($system));
        }
    }

    public function test_every_system_comes_back_after_losing_one_table_or_all(): void
    {
        $this->demo();
        foreach (Systems::ALL as $system) {
            [$before, $triggers] = [$this->rows($system), $this->triggers($system)];
            $this->assertNotSame([], $triggers);
            Backup::make($system, 'Test');
            foreach ([[Rebuild::TABLES[$system][0]], Rebuild::tables($system)] as $lost) {
                $this->lose($system, ...$lost);
                $this->artisan('autobattery:recover', ['system' => $system, '--no-interaction' => true])->assertSuccessful();
                $this->assertEquals($before, $this->rows($system), $system);
                $this->assertSame($triggers, $this->triggers($system), $system);
                $this->assertSame([], DB::connection($system)->select('pragma foreign_key_check'));
                $this->assertFalse(Rebuild::needed($system));
            }
        }
    }

    public function test_a_deleted_or_damaged_database_file_is_made_again(): void
    {
        $file = $this->storage.'/sales.sqlite';
        config(['database.connections.sales.database' => $file]);
        DB::purge('sales');
        $this->artisan('autobattery:install', ['--no-interaction' => true])->assertSuccessful();
        Customer::create(['name' => 'Ali']);
        Backup::make('sales', 'Test');
        foreach (['deleted', 'damaged'] as $how) {
            DB::purge('sales');
            $how === 'deleted' ? File::delete([$file, "$file-wal", "$file-shm"]) : File::put($file, str_repeat('not a database', 500));
            $this->artisan('autobattery:recover', ['system' => 'sales', '--no-interaction' => true])->assertSuccessful();
            $this->assertSame(['Ali'], Customer::pluck('name')->all(), $how);
        }
        $this->assertCount(1, File::glob("$file.damaged-*"));
    }

    public function test_the_restore_button_makes_lost_tables_again(): void
    {
        Customer::create(['name' => 'Ali']);
        $good = Backup::make('sales', 'Test');
        Filament::setCurrentPanel(Filament::getPanel('sales'));
        $this->actingAs($this->person('sales', 'admin@sales.my', ['name' => 'The admin', 'role' => 'admin']), 'sales');
        $this->lose('sales', 'payments', 'invoice_items');

        Livewire::test(BackupRecovery::class)->callAction('backUp')->assertNotified('Not done');
        $this->assertCount(1, Shelf::hq()->list('sales'), 'a half-empty backup is never made');

        Livewire::test(BackupRecovery::class)->callAction('restore', arguments: ['id' => $good['id'], 'here' => false])->assertNotified('Backup restored');
        $this->assertSame([], Rebuild::missing('sales'));
        $this->assertSame(['Ali'], Customer::pluck('name')->all());
    }

    public function test_incomplete_backups_are_skipped_and_without_one_nothing_changes(): void
    {
        Customer::create(['name' => 'Ali']);
        $this->lose('sales', 'payments');
        $this->artisan('autobattery:recover', ['system' => 'sales', '--no-interaction' => true])->expectsOutputToContain('There is no backup')->assertFailed();
        Shelf::hq()->put('sales', Backup::snapshot('sales'), []);
        $this->artisan('autobattery:recover', ['system' => 'sales', '--no-interaction' => true])->expectsOutputToContain('None of the backups')->assertFailed();
        $this->assertSame(['Ali'], Customer::pluck('name')->all());
        $this->expectException(BackupFailed::class);
        Backup::whole('sales');
    }

    public function test_nothing_missing_changes_nothing_and_hq_off_uses_the_copy_here(): void
    {
        Customer::create(['name' => 'Ali']);
        Backup::make('sales', 'Test');
        Customer::create(['name' => 'Mei']);
        $this->artisan('autobattery:recover', ['system' => 'sales', '--no-interaction' => true])->expectsOutputToContain('Nothing is missing')->assertSuccessful();
        $this->assertSame(2, Customer::count());

        config(['autobattery.pretend_offline' => ['hq']]);
        $this->lose('sales', 'customers');
        $this->artisan('autobattery:recover', ['system' => 'sales'])->expectsConfirmation('Everything entered in Sales after that is lost. Continue?', 'no')->assertSuccessful();
        $this->assertContains('customers', Rebuild::missing('sales'));
        $this->artisan('autobattery:recover', ['system' => 'sales'])->expectsConfirmation('Everything entered in Sales after that is lost. Continue?', 'yes')->assertSuccessful();
        $this->assertSame(['Ali'], Customer::pluck('name')->all());
    }

    public function test_lost_cache_tables_lose_no_records(): void
    {
        Customer::create(['name' => 'Never backed up']);
        $this->lose('sales', 'cache', 'cache_locks');
        $this->artisan('autobattery:recover', ['system' => 'sales', '--no-interaction' => true])->expectsOutputToContain('No data was lost')->assertSuccessful();
        $this->assertSame(['Never backed up'], Customer::pluck('name')->all());
        $this->assertSame([], Rebuild::missingHelpers('sales'));
    }

    public function test_postgresql_switched_off_is_not_called_lost(): void
    {
        config(['app.debug' => false]);
        Route::get('/hq/off', fn () => throw new QueryException('hq', 'select 1', [], new \PDOException('SQLSTATE[08006] [7] connection to server at "127.0.0.1", port 5432 failed: Connection refused')));
        $this->get('/hq/off')->assertStatus(503)->assertSee('database can', false)->assertDontSee('autobattery:recover');
    }

    public function test_the_page_says_how_to_bring_it_back(): void
    {
        config(['app.debug' => false]);
        $this->lose('sales', 'customers');
        Route::get('/sales/lost', fn () => Customer::count());
        $this->get('/sales/lost')->assertStatus(503)->assertSee('autobattery:recover')->assertDontSee('no such table');
    }
}
