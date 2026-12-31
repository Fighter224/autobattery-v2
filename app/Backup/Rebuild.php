<?php

namespace App\Backup;

use App\Database\Programs;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/** Makes a system's database and tables again after they were lost, ready for Backup to put the rows back. */
final class Rebuild
{
    /** Every table that holds a system's own records. A test compares this with what the migrations make. */
    public const TABLES = [
        'hq' => ['users', 'locations', 'backup_schedules'],
        'procurement' => ['suppliers', 'supplier_products', 'purchase_orders', 'purchase_order_lines', 'receipts', 'link_outbox', 'notifications'],
        'inventory' => ['products', 'stock_balances', 'stock_movements', 'transfers', 'transfer_lines', 'deliveries', 'delivery_lines', 'link_outbox', 'notifications'],
        'sales' => ['customers', 'vehicles', 'warranties', 'invoices', 'invoice_items', 'payments', 'link_outbox', 'notifications'],
        'accounting' => ['supplier_bills', 'supplier_payments', 'operating_expenses', 'link_outbox', 'notifications'],
    ];

    /** Tables of the framework, without records of the business. */
    private const HELPERS = ['cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];

    /** @return list<string> lost tables that hold nothing worth keeping: they can be made again without a backup */
    public static function missingHelpers(string $system): array
    {
        return array_values(array_diff([...self::HELPERS, ...($system === 'hq' ? ['sessions', 'password_reset_tokens'] : [])], self::tables($system)));
    }

    /** @return list<string> tables that should be there and are not. Empty while an update still has to be installed: its tables are new, not lost. */
    public static function missing(string $system): array
    {
        $there = self::tables($system);
        if (in_array('migrations', $there, true)) {
            $done = DB::connection($system)->table('migrations')->pluck('migration')->all();
            if ($done !== [] && array_diff(self::migrations($system), $done) !== []) {
                return [];
            }
        }

        return array_values(array_diff(['migrations', ...self::TABLES[$system]], $there));
    }

    /** Tables are missing, or an earlier rebuild stopped before the rows were back. */
    public static function needed(string $system): bool
    {
        return File::exists(self::marker($system)) || self::missing($system) !== [];
    }

    /** @return list<string> */
    public static function tables(string $system): array
    {
        $schema = DB::connection($system)->getSchemaBuilder();

        return $schema->getTableListing($schema->getCurrentSchemaListing(), false);
    }

    /** @return list<string> the names of this version's migrations, in order */
    public static function migrations(string $system): array
    {
        $names = array_map(fn ($f) => basename($f, '.php'), [...File::glob(database_path('migrations/*.php')), ...File::glob(database_path("migrations/$system/*.php"))]);
        sort($names);

        return $names;
    }

    /** True when the database can be opened and read. */
    public static function opens(string $system): bool
    {
        try {
            self::tables($system);

            return true;
        } catch (Throwable) {
            DB::purge($system);

            return false;
        }
    }

    /**
     * Makes the database when it is not there: an empty file for SQLite (a damaged file is kept next to it), or a database
     * and its user on the server. On a server this needs <DRIVER>_ADMIN in .env, or a user that may create databases.
     */
    public static function createDatabase(string $system): void
    {
        $config = config("database.connections.$system");
        DB::purge($system);
        if ($config['driver'] === 'sqlite') {
            $file = $config['database'];
            if (File::exists($file) && ! @rename($file, $file.'.damaged-'.now()->format('Ymd-His'))) {
                throw new BackupFailed("The damaged file $file is in use. Stop the app (Ctrl+C), then try again.");
            }
            File::delete(["$file-wal", "$file-shm"]); // left over from the lost file
            File::ensureDirectoryExists(dirname($file));
            if (! @touch($file)) {
                throw new BackupFailed("The file $file cannot be made. Check that the folder can be written to.");
            }

            return;
        }

        $prefix = strtoupper($system);
        $settings = ['DRIVER' => $config['driver'], 'HOST' => $config['host'], 'PORT' => $config['port'], 'DATABASE' => $config['database'],
            'USERNAME' => $config['username'], 'PASSWORD' => $config['password'] ?? ''];
        $env = ['DB_WAIT_TRIES' => '2'];
        foreach ($settings as $name => $value) {
            $env["{$prefix}_DB_$name"] = (string) $value;
        }
        $make = new Process([(new PhpExecutableFinder)->find(false), base_path('docker/prepare-databases.php'), $prefix], base_path(), $env, timeout: 120);
        $make->run();
        if (! $make->isSuccessful()) {
            throw new BackupFailed('The database could not be made. '.trim($make->getErrorOutput() ?: $make->getOutput()));
        }
        if (! self::opens($system)) {
            throw new BackupFailed("The database {$config['database']} still cannot be opened. Check {$prefix}_DB_* in .env.");
        }
    }

    /** Removes what is left and makes every table, trigger and stored procedure of this version, empty. */
    public static function run(string $system): void
    {
        File::ensureDirectoryExists(dirname(self::marker($system)));
        File::put(self::marker($system), now()->toIso8601String());
        $db = DB::connection($system);
        if ($db->getDriverName() === 'sqlite') {
            // One by one: Laravel empties the whole file, which other programs may have open.
            $db->getSchemaBuilder()->withoutForeignKeyConstraints(function () use ($db, $system) {
                foreach (self::tables($system) as $table) {
                    $db->statement('drop table '.$db->getQueryGrammar()->wrapTable($table));
                }
            });
        } else {
            $db->getSchemaBuilder()->dropAllTables();
        }
        $code = Artisan::call('migrate', ['--database' => $system, '--force' => true, '--realpath' => true,
            '--path' => [database_path('migrations'), database_path("migrations/$system")]]);
        if ($code !== 0 || self::missing($system) !== []) {
            throw new BackupFailed('The tables could not be made: '.trim(Artisan::output()));
        }
        Programs::install($system);
    }

    /** The rows are back. */
    public static function done(string $system): void
    {
        File::delete(self::marker($system));
    }

    private static function marker(string $system): string
    {
        return storage_path("app/private/backups-here/$system-rebuilding.txt");
    }
}
