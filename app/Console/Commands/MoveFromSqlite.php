<?php

namespace App\Console\Commands;

use App\Backup\Backup;
use App\Support\Systems;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDO;
use Throwable;

/**
 * Copies a system's data from its old SQLite file into the database it uses now (MySQL, PostgreSQL or SQL Server).
 * Run it after changing <SYSTEM>_DB_DRIVER in .env and running autobattery:install, which makes the empty tables.
 */
class MoveFromSqlite extends Command
{
    protected $signature = 'autobattery:move-from-sqlite {--file= : The SQLite file, when there is one system here and its file is not database/<system>.sqlite}';

    protected $description = "Copy this computer's systems from their old SQLite files into the databases they use now";

    public function handle(): int
    {
        $systems = array_values(array_filter(Systems::running(), fn ($s) => DB::connection($s)->getDriverName() !== 'sqlite'));
        if ($systems === []) {
            $this->error('Every system here still uses SQLite. First set <SYSTEM>_DB_DRIVER (mysql, pgsql or sqlsrv) and its database settings in .env, then run php artisan autobattery:install.');

            return self::FAILURE;
        }
        if ($this->option('file') && count($systems) > 1) {
            $this->error('--file works when this computer runs one system.');

            return self::FAILURE;
        }

        $failed = false;
        foreach ($systems as $system) {
            $label = Systems::label($system);
            $file = $this->option('file') ?: database_path("$system.sqlite");
            if (! File::exists($file) || File::size($file) === 0) {
                $this->error("$label: there is no SQLite file at $file. Nothing was changed.");
                $failed = true;

                continue;
            }
            $db = DB::connection($system);
            $where = $db->getDriverTitle().' database '.$db->getDatabaseName();
            if (! $this->confirm("$label: replace everything in the $where with the data in $file?", true)) {
                continue;
            }
            try {
                Backup::apply($system, $this->readSqlite($file), 'Moved from SQLite');
                $this->info("$label: copied into the $where.");
                $this->line('  What was in it before is kept on this computer: Settings → Backup & recovery, "Before restore".');
            } catch (Throwable $e) {
                $failed = true;
                $this->error("$label: not copied, nothing was changed. ".$e->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** The SQLite file, copied consistently and compressed like a backup. */
    private function readSqlite(string $file): string
    {
        $copy = storage_path('app/private/backups-here/'.uniqid('move-', true).'.tmp');
        File::ensureDirectoryExists(dirname($copy));
        try {
            $pdo = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('VACUUM INTO '.$pdo->quote($copy));
            $pdo = null; // closes the file, so Windows lets go of it

            return gzencode(File::get($copy), 6);
        } finally {
            File::delete($copy);
        }
    }
}
