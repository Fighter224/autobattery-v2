<?php

namespace App\Console\Commands;

use App\Backup\Backup;
use App\Backup\Shelf;
use App\Database\Programs;
use App\Database\Triggers;
use App\Link\Sync;
use App\Support\Systems;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Creates the tables, starting data and first login for every system this computer runs. */
class Install extends Command
{
    protected $signature = 'autobattery:install {--fresh : Delete every table first (all data is lost)} {--demo : Load the ready-made example business, the same on every computer}';

    protected $description = 'Set up the databases of the systems this computer runs';

    /** Starting data per system: table => file in database/starter/<system>/ */
    private const STARTER = ['hq' => ['locations'], 'inventory' => ['products'], 'sales' => ['warranties']];

    /** A table the example business fills: when it has rows, the example is not loaded over them. */
    private const DEMO_CHECK = ['hq' => 'users', 'procurement' => 'suppliers', 'inventory' => 'products', 'sales' => 'customers', 'accounting' => 'supplier_bills'];

    public function handle(): int
    {
        // Inventory before Procurement: Procurement's update checks that Inventory has every delivery line.
        $systems = collect(Systems::running())->sortBy(fn (string $s) => ['hq' => 0, 'inventory' => 1][$s] ?? 2)->values()->all();
        if ($systems === []) {
            $this->error('No systems set. Set AUTOBATTERY_SYSTEMS in .env, for example AUTOBATTERY_SYSTEMS=sales.');

            return self::FAILURE;
        }
        if ($this->option('fresh') && ! $this->confirm('Delete every table of '.implode(', ', $systems).'?', ! $this->input->isInteractive())) {
            return self::FAILURE;
        }

        foreach ($systems as $system) {
            $this->components->info(Systems::label($system));
            $config = config("database.connections.$system");
            if ($config['driver'] === 'sqlite' && $config['database'] !== ':memory:' && ! file_exists($config['database'])) {
                touch($config['database']);
            }
            $hadData = ! $this->option('fresh') && ! DB::connection($system)->getSchemaBuilder()->hasTable('migrations') && Shelf::local()->list($system) !== [];
            $this->keepOldVersion($system);
            $this->call($this->option('fresh') ? 'migrate:fresh' : 'migrate', [
                '--database' => $system, '--force' => true, '--realpath' => true,
                '--path' => [database_path('migrations'), database_path("migrations/$system")],
            ]);
            Programs::install($system); // also when nothing was migrated: this version's triggers and stored procedure
            if ($this->option('demo') && ! $this->loadDemo($system)) {
                return self::FAILURE;
            }
            $this->starterData($system);
            if ($hadData) {
                $this->components->warn(Systems::label($system)." had data before, and starts empty now. To bring it back: php artisan autobattery:recover $system --force");
            }
            if ($system === 'hq') {
                $this->firstLogins();
            }
        }

        // Send anything still waiting.
        foreach ($systems as $system) {
            foreach (Sync::run($system) as $line) {
                $this->line('  '.Systems::label($system).': '.$line);
            }
        }
        // Today's reminders for the bell (low stock, bills due, unpaid invoices), so it is not empty until the next hour.
        $this->callSilently('autobattery:notify-daily');
        $this->newLine();
        $this->components->info('Done. Open '.url('/').' and sign in with <system>@gmail.com / autobattery123 (for example hq@gmail.com).');

        return self::SUCCESS;
    }

    /** Runs the insert statements of database/sql/<database>/demo/<system>.sql (SQLite reads the PostgreSQL ones). */
    private function loadDemo(string $system): bool
    {
        $db = DB::connection($system);
        if ($db->table(self::DEMO_CHECK[$system])->exists()) {
            $this->error('  There is already data here, so the example business was not loaded. To replace it (all data is lost): php artisan autobattery:install --fresh --demo');

            return false;
        }
        $folder = ['mysql' => 'mysql', 'mariadb' => 'mysql', 'sqlsrv' => 'sqlserver'][$db->getDriverName()] ?? 'postgresql';
        $sql = str_replace("\r\n", "\n", file_get_contents(database_path("sql/$folder/demo/$system.sql")));
        $rows = array_filter(preg_split($folder === 'sqlserver' ? '/\nGO\n\s*/' : '/;\n\s*\n/', $sql),
            fn ($s) => str_starts_with($s, 'insert into') && ! preg_match('/^insert into .migrations/', $s));
        // The rows already have the triggers' results in them.
        $db->transaction(fn () => Triggers::quietly($db, $system, fn () => array_map(fn ($s) => $db->unprepared($s), $rows)));
        $this->line('  example business loaded');

        return true;
    }

    private function starterData(string $system): void
    {
        foreach (self::STARTER[$system] ?? [] as $table) {
            $db = DB::connection($system);
            if ($db->table($table)->exists()) {
                continue;
            }
            $rows = json_decode(file_get_contents(database_path("starter/$system/$table.json")), true);
            foreach (array_chunk($rows, 50) as $chunk) {
                $db->table($table)->insert($chunk);
            }
            $this->line("  $table: ".count($rows).' rows');
        }
    }

    /** HQ keeps every account: its own admin and one for each of the other systems, so each laptop has a first login. */
    private function firstLogins(): void
    {
        $users = fn () => DB::connection('hq')->table('users');
        foreach (Systems::ALL as $system) {
            $email = "$system@gmail.com";
            if ($users()->where('email', $email)->exists()) {
                continue;
            }
            $users()->insert([
                'name' => Systems::label($system).' admin', 'email' => $email, 'password' => Hash::make('autobattery123'),
                'is_admin' => true, 'role' => 'admin', 'active' => true, 'staff_uuid' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->line("  login: $email / autobattery123 (change it after the first login)");
        }
    }

    /** Before a system's copied tables are removed: a backup on this computer, in case the old version is needed again. */
    private function keepOldVersion(string $system): void
    {
        $schema = DB::connection($system)->getSchemaBuilder();
        if ($system !== 'hq' && ! $this->option('fresh') && collect(['users', 'incoming_orders', 'receipt_lines'])->contains(fn (string $t) => $schema->hasTable($t) && DB::connection($system)->table($t)->exists())) {
            Shelf::local()->put($system, Backup::snapshot($system), ['by' => 'Update', 'kind' => 'before update']);
            $this->line('  saved a backup of the data as it was before this update');
        }
    }
}
