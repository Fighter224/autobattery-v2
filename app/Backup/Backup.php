<?php

namespace App\Backup;

use App\Link\Link;
use App\Link\LinkUnavailable;
use App\Link\Refs;
use App\Link\Sync;
use App\Support\Systems;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDO;
use Throwable;

/**
 * Backing up and restoring the system that runs here. The files are kept at HQ, but only the system itself can restore
 * its data: HQ never writes to another system.
 */
final class Backup
{
    /** Not part of the business: who is signed in now, caches, and the list of installed migrations. */
    private const SKIP = ['migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens'];

    /** Seconds allowed for sending a whole database. */
    private const TIMEOUT = 120;

    /** What a web server accepts in one request (PHP's post_max_size is 8 MB unless changed). */
    private const MAX_BYTES = 5_500_000;

    /** Saves a copy here, then sends it to HQ. Throws LinkUnavailable when HQ is off; the copy here is kept. */
    public static function make(string $system, string $by, string $kind = 'manual'): array
    {
        $gz = self::snapshot($system);
        $about = ['by' => $by, 'kind' => $kind];
        Shelf::local()->put($system, $gz, $about);

        $info = $system === 'hq'
            ? Shelf::hq()->put('hq', $gz, $about)
            : Link::call('hq', 'backup.store', $about + ['system' => $system, 'data' => base64_encode($gz), 'sha256' => hash('sha256', $gz)], self::TIMEOUT);
        File::put(self::sentMarker($system), now()->toIso8601String());

        return $info;
    }

    /** HQ: one backup of every system, taken together. @return array<string, ?string> system => problem, or null when done */
    public static function makeAll(string $by): array
    {
        $result = [];
        foreach (Systems::ALL as $system) {
            try {
                // The system sends its data in the answer, so it never has to call HQ back while HQ is waiting.
                $gz = $system === 'hq' ? self::snapshot('hq') : self::unpack(Link::call($system, 'backup.make', [], self::TIMEOUT));
                Shelf::hq()->put($system, $gz, ['by' => $by, 'kind' => 'all systems']);
                $result[$system] = null;
            } catch (Throwable $e) {
                report($e);
                $result[$system] = $e->getMessage();
            }
        }

        return $result;
    }

    /** @return list<array> HQ's backups of this system, newest first */
    public static function versions(string $system): array
    {
        return $system === 'hq' ? Shelf::hq()->list('hq') : Link::call('hq', 'backup.list', ['system' => $system])['backups'] ?? [];
    }

    /** Puts back one version, from HQ or from the copies on this computer. */
    public static function restore(string $system, string $id, bool $fromHere, string $by): void
    {
        self::apply($system, self::fetch($system, $id, $fromHere), $by);
    }

    /** One backup file, checked against its fingerprint. HQ reads its own folder; the others ask HQ. */
    public static function fetch(string $system, string $id, bool $fromHere): string
    {
        if (! $fromHere && ! Systems::runsHere('hq')) {
            return self::unpack(Link::call('hq', 'backup.get', ['system' => $system, 'id' => $id], self::TIMEOUT));
        }
        if (! $fromHere && in_array('hq', config('autobattery.pretend_offline'), true)) {
            throw new LinkUnavailable('HQ is set to look offline.');
        }
        $found = ($fromHere ? Shelf::local() : Shelf::hq())->get($system, $id);
        if (! hash_equals($found['info']['sha256'], hash('sha256', $found['gz']))) {
            throw new BackupFailed('This backup file is damaged. Choose another one.');
        }

        return $found['gz'];
    }

    /**
     * Puts back the data in a backup file: one fetched above, or one the admin uploaded. The current data is saved here
     * first, and everything is replaced in one transaction: if anything goes wrong, nothing has changed.
     */
    public static function apply(string $system, string $gz, string $by): void
    {
        $sqlite = @gzdecode($gz);
        if ($sqlite === false) {
            throw new BackupFailed('This is not a complete AutoBattery backup file. Choose another one.');
        }

        $file = self::tempFile();
        try {
            File::put($file, $sqlite);
            self::check($system, $file);
            Shelf::local()->put($system, self::snapshot($system), ['by' => $by, 'kind' => 'before restore']);
            self::replace($system, $file);
        } finally {
            File::delete($file);
        }

        // Bring the copied lists and staff logins up to date again. When the others are off, the next sync does it.
        Refs::forget();
        Sync::run($system);
    }

    /** True when the last backup that reached HQ is a day old, or there is none. */
    public static function due(string $system): bool
    {
        $file = self::sentMarker($system);

        return ! File::exists($file) || now()->subDay()->gte(File::get($file));
    }

    /** The whole database as one compressed file. Safe while people are working. */
    public static function snapshot(string $system): string
    {
        $db = DB::connection($system);
        if ($db->getDriverName() !== 'sqlite') {
            throw new BackupFailed(Systems::label($system).' uses '.$db->getDriverTitle().". Backup works with SQLite only for now; use that database server's own backup tool.");
        }
        $file = self::tempFile();
        try {
            $db->getPdo()->exec('VACUUM INTO '.$db->getPdo()->quote($file));
            $gz = gzencode(File::get($file), 6);
        } finally {
            File::delete($file);
        }
        if (strlen($gz) > self::MAX_BYTES) {
            throw new BackupFailed('The database has grown too big to send as one backup.');
        }

        return $gz;
    }

    /** Reads {data, sha256} sent by another system. */
    public static function unpack(array $sent): string
    {
        $gz = base64_decode((string) ($sent['data'] ?? ''), true);
        if (! $gz || ! hash_equals(hash('sha256', $gz), (string) ($sent['sha256'] ?? ''))) {
            throw new BackupFailed('The backup arrived damaged. Try again.');
        }

        return $gz;
    }

    private static function check(string $system, string $file): void
    {
        $migrations = 'select migration from migrations order by migration';
        try {
            $backup = new PDO("sqlite:$file", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $healthy = $backup->query('pragma integrity_check')->fetchColumn() === 'ok';
            $theirs = $backup->query($migrations)->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable) {
            $healthy = false;
        }
        $backup = null; // closes the file, so Windows lets us delete it
        if (! $healthy) {
            throw new BackupFailed('This backup file is damaged. Choose another one.');
        }
        if ($theirs !== DB::connection($system)->getPdo()->query($migrations)->fetchAll(PDO::FETCH_COLUMN)) {
            throw new BackupFailed('This backup was made by a different version of AutoBattery, or for another system, so its tables do not match. Nothing was changed.');
        }
    }

    /** Copies the rows instead of swapping the file: other programs may have the database open. */
    private static function replace(string $system, string $file): void
    {
        $pdo = DB::connection($system)->getPdo();
        $pdo->exec('ATTACH DATABASE '.$pdo->quote($file).' AS backup');
        try {
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                $pdo->exec('PRAGMA defer_foreign_keys = ON'); // links between tables are checked at the end
                $tables = array_diff($pdo->query("select name from main.sqlite_master where type = 'table' and name not like 'sqlite_%'")
                    ->fetchAll(PDO::FETCH_COLUMN), self::SKIP);
                foreach ($tables as $table) {
                    $pdo->exec("DELETE FROM main.\"$table\"");
                }
                foreach ($tables as $table) {
                    $columns = implode(', ', array_map(fn ($c) => '"'.$c['name'].'"', $pdo->query("pragma main.table_info(\"$table\")")->fetchAll(PDO::FETCH_ASSOC)));
                    $pdo->exec("INSERT INTO main.\"$table\" ($columns) SELECT $columns FROM backup.\"$table\"");
                }
                $pdo->exec('COMMIT');
            } catch (Throwable $e) {
                $pdo->exec('ROLLBACK');
                throw $e;
            }
        } finally {
            $pdo->exec('DETACH DATABASE backup');
        }
    }

    private static function sentMarker(string $system): string
    {
        File::ensureDirectoryExists(storage_path('app/private/backups-here'));

        return storage_path("app/private/backups-here/$system-last-sent.txt");
    }

    private static function tempFile(): string
    {
        File::ensureDirectoryExists(storage_path('app/private/backups-here'));

        return storage_path('app/private/backups-here/'.uniqid('work-', true).'.tmp');
    }
}
