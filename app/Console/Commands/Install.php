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
    protected $signature = 'autobattery:install {--fresh : Delete every table first (all data is lost)}';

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
            if ($config['driver'] === 'sqlite' && ! file_exists($config['database'])) {
                touch($config['database']);
            }
            $this->call($this->option('fresh') ? 'migrate:fresh' : 'migrate', [
                '--database' => $system, '--force' => true, '--realpath' => true,
                '--path' => [database_path('migrations'), database_path("migrations/$system")],
            ]);
            $this->starterData($system);
            $this->firstLogin($system);
        }

        // Fill each system's copies of the others' lists (works straight away when they run on this computer).
        foreach ($systems as $system) {
            foreach (Sync::run($system) as $line) {
                $this->line('  '.Systems::label($system).': '.$line);
            }
        }
        $this->newLine();
        $this->components->info('Done. Open '.url('/').' and sign in with <system>@gmail.com / autobattery123 (for example hq@gmail.com).');

        return self::SUCCESS;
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

    private function firstLogin(string $system): void
    {
        $db = DB::connection($system);
        $email = "$system@gmail.com";
        if ($db->table('users')->where('email', $email)->exists()) {
            return;
        }
        $db->table('users')->insert([
            'name' => Systems::label($system).' admin', 'email' => $email, 'password' => Hash::make('autobattery123'),
            'is_admin' => true, 'role' => 'admin', 'active' => true,
            // The HQ admin is also staff, so this login is copied to every other system.
            'staff_uuid' => $system === 'hq' ? (string) Str::uuid() : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->line("  login: $email / autobattery123 (change it after the first login)");
    }
}
