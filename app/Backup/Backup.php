<?php

namespace App\Backup;

use App\Database\Triggers;
use App\Link\Link;
use App\Link\LinkUnavailable;
use App\Link\Sync;
use App\Support\Proofs;
use App\Support\Systems;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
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

    /** Updates that change no table: a backup from before them still fits. */
    private const SAME_TABLES = ['2026_12_31_160000_add_triggers_and_procedure'];

    /** Seconds allowed for sending a whole database. */
    private const TIMEOUT = 120;

    /** What a web server accepts in one request (PHP's post_max_size is 8 MB unless changed). */
    private const MAX_BYTES = 5_500_000;

    /** Saves a copy here, then sends it to HQ. Throws LinkUnavailable when HQ is off; the copy here is kept. */
    public static function make(string $system, string $by, string $kind = 'manual'): array
    {
        $gz = self::whole($system);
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
                $gz = $system === 'hq' ? self::whole('hq') : self::unpack(Link::call($system, 'backup.make', [], self::TIMEOUT));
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
    /** @return array{back: int, missing: int, hq_off: bool} pictures brought back from HQ (see apply) */
    public static function restore(string $system, string $id, bool $fromHere, string $by): array
    {
        return self::apply($system, self::fetch($system, $id, $fromHere), $by);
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
     * When tables are missing, every table is made again first. That cannot be undone halfway, so it is remembered until the
     * rows are back (see Rebuild).
     */
    public static function apply(string $system, string $gz, string $by, bool $rebuild = false): array
    {
        $rebuild = $rebuild || Rebuild::needed($system) || Rebuild::missingHelpers($system) !== [];
        $file = self::unzip($gz);
        try {
            self::check($system, $file, $rebuild);
            if (Rebuild::tables($system) !== []) {
                Shelf::local()->put($system, self::snapshot($system), ['by' => $by, 'kind' => 'before restore']);
            }
            if ($rebuild) {
                @set_time_limit(0);
                try {
                    Rebuild::run($system);
                    self::replace($system, $file);
                } catch (Throwable $e) {
                    report($e);
                    throw new BackupFailed('The recovery stopped halfway, so this system is not complete. The backup is not damaged: run php artisan autobattery:recover '.$system.'. The problem: '.$e->getMessage());
                }
                Rebuild::done($system);
            } else {
                self::replace($system, $file);
            }
        } finally {
            File::delete($file);
        }

        Sync::run($system); // sends events that were waiting in the backup

        // Payment and receipt pictures the restored data points to, but this computer no longer has: HQ keeps copies.
        return Proofs::bringBack($system);
    }

    /** Throws BackupFailed when this file cannot bring the whole system back. Changes nothing. */
    public static function inspect(string $system, string $gz): void
    {
        $file = self::unzip($gz);
        try {
            self::check($system, $file, rebuild: true);
        } finally {
            File::delete($file);
        }
    }

    /** The backup as a SQLite file. The caller deletes it. */
    private static function unzip(string $gz): string
    {
        $sqlite = @gzdecode(Seal::open($gz));
        if ($sqlite === false) {
            throw new BackupFailed('This is not a complete AutoBattery backup file. Choose another one.');
        }
        $file = self::tempFile();
        File::put($file, $sqlite);

        return $file;
    }

    /** A snapshot to keep as a backup. Refused while tables are missing: it would look like the newest good backup. */
    public static function whole(string $system): string
    {
        if (Rebuild::needed($system)) {
            throw new BackupFailed(Systems::label($system).' has lost tables, so no new backup was made. Restore an earlier one, or run php artisan autobattery:recover '.$system);
        }

        return self::snapshot($system);
    }

    /** "3 pictures brought back from HQ." for the screen, or null when there was nothing to bring back. */
    public static function picturesNote(array $pictures): ?string
    {
        $count = fn (int $n) => $n === 1 ? '1 picture' : "$n pictures";
        $notes = array_filter([
            $pictures['back'] ? $count($pictures['back']).' brought back from HQ.' : null,
            $pictures['missing'] ? $count($pictures['missing']).($pictures['hq_off']
                ? " not brought back: HQ can't be reached. Each one is fetched from HQ when it is opened."
                : ' not found at HQ either.') : null,
        ]);

        return $notes ? implode(' ', $notes) : null;
    }

    /**
     * True when a backup time set at HQ has passed and no backup reached HQ since then. After the computer was off for
     * several backup times, only the latest counts: one catch-up backup. Until HQ's schedule is known: once a day.
     */
    public static function due(string $system): bool
    {
        $file = self::sentMarker($system);
        if (! File::exists($file)) {
            return true;
        }
        $sent = Carbon::parse(trim(File::get($file)));
        $schedule = Schedule::of($system);

        return $schedule === null ? now()->subDay()->gte($sent) : $sent->lt(Schedule::lastSlot($schedule['times']));
    }

    /**
     * The whole database as one compressed and encrypted (Seal) SQLite file, whatever database the system uses, so every backup can be checked,
     * downloaded and restored the same way. Safe while people are working.
     */
    public static function snapshot(string $system): string
    {
        $db = DB::connection($system);
        $file = self::tempFile();
        try {
            if ($db->getDriverName() === 'sqlite') {
                $db->getPdo()->exec('VACUUM INTO '.$db->getPdo()->quote($file));
            } else {
                self::copyToFile($db, $file);
            }
            $gz = Seal::close(gzencode(File::get($file), 6));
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

    private static function check(string $system, string $file, bool $rebuild): void
    {
        $migrations = 'select migration from migrations order by migration';
        try {
            $backup = new PDO("sqlite:$file", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $healthy = $backup->query('pragma integrity_check')->fetchColumn() === 'ok';
            $theirs = $backup->query($migrations)->fetchAll(PDO::FETCH_COLUMN);
            $tables = $backup->query("select name from sqlite_master where type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable) {
            $healthy = false;
        }
        $backup = null; // closes the file, so Windows lets us delete it
        if (! $healthy) {
            throw new BackupFailed('This backup file is damaged. Choose another one.');
        }
        // A rebuild makes this version's tables; its own list of migrations may be lost too.
        $ours = $rebuild ? Rebuild::migrations($system) : DB::connection($system)->getPdo()->query($migrations)->fetchAll(PDO::FETCH_COLUMN);
        if (array_values(array_diff($theirs, self::SAME_TABLES)) !== array_values(array_diff($ours, self::SAME_TABLES))) {
            throw new BackupFailed('This backup was made by a different version of AutoBattery, or for another system, so its tables do not match. Nothing was changed.');
        }
        if ($lost = array_diff(Rebuild::TABLES[$system], $tables)) {
            throw new BackupFailed('This backup was made after tables were lost ('.implode(', ', $lost).' not in it). Choose an earlier one. Nothing was changed.');
        }
    }

    /** Copies the rows instead of swapping the file: other programs may have the database open. */
    private static function replace(string $system, string $file): void
    {
        if (DB::connection($system)->getDriverName() !== 'sqlite') {
            self::replaceOnServer(DB::connection($system), $system, $file);

            return;
        }
        $pdo = DB::connection($system)->getPdo();
        $pdo->exec('ATTACH DATABASE '.$pdo->quote($file).' AS backup');
        try {
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                $pdo->exec('PRAGMA defer_foreign_keys = ON'); // links between tables are checked at the end
                $tables = array_diff($pdo->query("select name from main.sqlite_master where type = 'table' and name not like 'sqlite_%'")
                    ->fetchAll(PDO::FETCH_COLUMN), self::SKIP);
                Triggers::quietly(DB::connection($system), $system, function () use ($pdo, $tables) {
                    foreach ($tables as $table) {
                        $pdo->exec("DELETE FROM main.\"$table\"");
                    }
                    foreach ($tables as $table) {
                        $columns = implode(', ', array_map(fn ($c) => '"'.$c['name'].'"', $pdo->query("pragma main.table_info(\"$table\")")->fetchAll(PDO::FETCH_ASSOC)));
                        $pdo->exec("INSERT INTO main.\"$table\" ($columns) SELECT $columns FROM backup.\"$table\"");
                    }
                });
                $pdo->exec('COMMIT');
            } catch (Throwable $e) {
                $pdo->exec('ROLLBACK');
                throw $e;
            }
        } finally {
            $pdo->exec('DETACH DATABASE backup');
        }
    }

    /** SQL Server, MySQL or PostgreSQL: every table's rows, read in one transaction so they match, into a new SQLite file. */
    private static function copyToFile(Connection $db, string $file): void
    {
        $out = new PDO("sqlite:$file", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $out->exec('PRAGMA journal_mode = OFF');
        $out->exec('PRAGMA synchronous = OFF');
        $out->beginTransaction();
        $restore = self::readConsistently($db);
        try {
            foreach (self::serverTables($db, keepMigrations: true) as $table) {
                $columns = array_column($db->getSchemaBuilder()->getColumns($table), 'name');
                $quoted = implode(', ', array_map(fn ($c) => '"'.str_replace('"', '""', $c).'"', $columns));
                // No column types: SQLite keeps each value exactly as the server gave it.
                $out->exec("CREATE TABLE \"$table\" ($quoted)");
                $insert = $out->prepare("INSERT INTO \"$table\" ($quoted) VALUES (".implode(', ', array_fill(0, count($columns), '?')).')');
                $rows = $db->getPdo()->query('select '.implode(', ', array_map(fn ($c) => $db->getQueryGrammar()->wrap($c), $columns)).' from '.$db->getQueryGrammar()->wrapTable($table));
                while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                    $insert->execute($row);
                }
                $rows->closeCursor();
            }
        } finally {
            $restore();
        }
        $out->commit();
        $out = null; // closes the file, so Windows lets us read and delete it
    }

    /** Starts a transaction that sees the data as it was at one moment. @return callable that ends it */
    private static function readConsistently(Connection $db): callable
    {
        $pdo = $db->getPdo();
        switch ($db->getDriverName()) {
            case 'sqlsrv':
                // SNAPSHOT does not hold up the people working; it needs ALLOW_SNAPSHOT_ISOLATION on the database.
                $snapshot = (int) $pdo->query('select snapshot_isolation_state from sys.databases where name = db_name()')->fetchColumn() === 1;
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL '.($snapshot ? 'SNAPSHOT' : 'REPEATABLE READ'));
                $pdo->beginTransaction();

                return function () use ($pdo) {
                    $pdo->rollBack();
                    $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                };
            case 'pgsql':
                $pdo->beginTransaction();
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

                return fn () => $pdo->rollBack();
            default: // MySQL, MariaDB
                $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');

                return fn () => $pdo->exec('ROLLBACK');
        }
    }

    /**
     * SQL Server, MySQL or PostgreSQL: replaces every table's rows with the backup's, in one transaction. Tables are
     * emptied children first and filled parents first, so the links between them hold at every step.
     */
    private static function replaceOnServer(Connection $db, string $system, string $file): void
    {
        $backup = new PDO("sqlite:$file", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $schema = $db->getSchemaBuilder();
        $grammar = $db->getQueryGrammar();
        $tables = self::parentsFirst($db, self::serverTables($db, keepMigrations: false));
        try {
            $db->transaction(fn () => Triggers::quietly($db, $system, function () use ($db, $backup, $schema, $grammar, $tables) {
                foreach (array_reverse($tables) as $table) {
                    $db->table($table)->delete();
                }
                foreach ($tables as $table) {
                    $columns = $schema->getColumns($table);
                    $names = array_column($columns, 'name');
                    $serial = array_values(array_filter($columns, fn ($c) => $c['auto_increment']))[0]['name'] ?? null;
                    $identity = $db->getDriverName() === 'sqlsrv' && $serial !== null;
                    if ($identity) {
                        // Not prepared: SQL Server would forget the setting when that one statement ends.
                        $db->unprepared('SET IDENTITY_INSERT '.$grammar->wrapTable($table).' ON');
                    }
                    // SQL Server takes at most 2100 values and 1000 rows in one statement.
                    $perInsert = max(1, min(1000, intdiv(2000, max(1, count($names)))));
                    $rows = $backup->query('select '.implode(', ', array_map(fn ($c) => '"'.str_replace('"', '""', $c).'"', $names))." from \"$table\"");
                    // PostgreSQL does not take 1 and 0 for true and false.
                    $flags = array_keys(array_filter(array_combine($names, array_column($columns, 'type_name')), fn ($type) => in_array($type, ['bool', 'boolean'], true)));
                    $chunk = [];
                    while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                        $row = array_combine($names, $row);
                        foreach ($flags as $flag) {
                            $row[$flag] = $row[$flag] === null ? null : (bool) $row[$flag];
                        }
                        if ($db->getDriverName() === 'sqlsrv') {
                            // One insert has one type per column: 187 in one row would turn 231.2 in the next into a whole
                            // number. As text, each value is converted to its column's own type.
                            $row = array_map(fn ($v) => is_int($v) || is_float($v) ? (string) $v : $v, $row);
                        }
                        $chunk[] = $row;
                        if (count($chunk) === $perInsert) {
                            $db->table($table)->insert($chunk);
                            $chunk = [];
                        }
                    }
                    if ($chunk !== []) {
                        $db->table($table)->insert($chunk);
                    }
                    $rows->closeCursor();
                    if ($identity) {
                        $db->unprepared('SET IDENTITY_INSERT '.$grammar->wrapTable($table).' OFF');
                    }
                    if ($serial !== null && $db->getDriverName() === 'pgsql') {
                        // Numbering carries on after the restored rows.
                        $db->statement("select setval(pg_get_serial_sequence(?, ?), coalesce(max({$grammar->wrap($serial)}), 1), max({$grammar->wrap($serial)}) is not null) from {$grammar->wrapTable($table)}", [$table, $serial]);
                    }
                }
            }));
        } finally {
            $backup = null; // closes the file, so Windows lets us delete it
        }
    }

    /** @return list<string> this database's own tables, without SKIP */
    private static function serverTables(Connection $db, bool $keepMigrations): array
    {
        $schema = $db->getSchemaBuilder();
        $skip = $keepMigrations ? array_diff(self::SKIP, ['migrations']) : self::SKIP;

        return array_values(array_diff($schema->getTableListing($schema->getCurrentSchemaListing(), false), $skip));
    }

    /** @param list<string> $tables @return list<string> a table always after the tables its foreign keys point to */
    private static function parentsFirst(Connection $db, array $tables): array
    {
        $needs = [];
        foreach ($tables as $table) {
            $needs[$table] = array_values(array_intersect(array_diff(array_column($db->getSchemaBuilder()->getForeignKeys($table), 'foreign_table'), [$table]), $tables));
        }
        $ordered = [];
        while ($needs !== []) {
            $ready = array_keys(array_filter($needs, fn ($parents) => array_diff($parents, $ordered) === []));
            if ($ready === []) {
                throw new BackupFailed('The tables point to each other in a circle, so they cannot be restored one by one. Nothing was changed.');
            }
            foreach ($ready as $table) {
                $ordered[] = $table;
                unset($needs[$table]);
            }
        }

        return $ordered;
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
