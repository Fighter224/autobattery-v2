<?php

namespace App\Console\Commands;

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

    public function handle(): int
    {
        $systems = Systems::running();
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
            $this->call($this->option('fresh') ? 'migrate:fresh' : 'migrate', [
                '--database' => $system, '--force' => true, '--realpath' => true,
                '--path' => [database_path('migrations'), database_path("migrations/$system")],
            ]);
            if ($this->option('demo') && ! $this->loadDemo($system)) {
                return self::FAILURE;
            }
            $this->starterData($system);
            $this->firstLogin($system);
        }

        // Fill each system's copies of the others' lists (works straight away when they run on this computer).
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
        if ($db->table('users')->exists()) {
            $this->error('  There is already data here, so the example business was not loaded. To replace it (all data is lost): php artisan autobattery:install --fresh --demo');

            return false;
        }
        $folder = ['mysql' => 'mysql', 'mariadb' => 'mysql', 'sqlsrv' => 'sqlserver'][$db->getDriverName()] ?? 'postgresql';
        $sql = str_replace("\r\n", "\n", file_get_contents(database_path("sql/$folder/demo/$system.sql")));
        $rows = array_filter(preg_split($folder === 'sqlserver' ? '/\nGO\n\s*/' : '/;\n\s*\n/', $sql),
            fn ($s) => str_starts_with($s, 'insert into') && ! preg_match('/^insert into .migrations/', $s));
        $db->transaction(fn () => array_map(fn ($s) => $db->unprepared($s), $rows));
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

    /** The system's own account works without HQ. The <system>.hq accounts belong to HQ, which checks them at every sign-in. */
    private function firstLogin(string $system): void
    {
        // The HQ admin is also staff, so this login is copied to every other system.
        $logins = [["$system@gmail.com", Systems::label($system).' admin', 'admin', $system === 'hq']];
        if ($system === 'hq') {
            foreach (array_diff(Systems::ALL, ['hq']) as $other) {
                $logins[] = ["$other.hq@gmail.com", Systems::label($other).' (HQ account)', 'manager', true];
            }
        }
        $users = fn () => DB::connection($system)->table('users');
        foreach ($logins as [$email, $name, $role, $fromHq]) {
            if ($users()->where('email', $email)->exists()) {
                continue;
            }
            $users()->insert([
                'name' => $name, 'email' => $email, 'password' => Hash::make('autobattery123'),
                'is_admin' => $role === 'admin', 'role' => $role, 'active' => true, 'staff_uuid' => $fromHq ? (string) Str::uuid() : null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->line("  login: $email / autobattery123 (change it after the first login)");
        }
    }
}
