<?php

namespace App\Support;

/** Used by config/database.php to build the connection of each system from <PREFIX>_DB_* in .env. */
final class Connections
{
    public static function for(string $prefix, string $driver, string $database, bool $driverFromEnv = true): array
    {
        $driver = $driverFromEnv ? env($prefix.'_DB_DRIVER', $driver) : $driver;
        if ($driver === 'sqlite') {
            return [
                'driver' => 'sqlite',
                'database' => env($prefix.'_DB_SQLITE_FILE', database_path(strtolower($prefix).'.sqlite')),
                'prefix' => '',
                'foreign_key_constraints' => true,
                'busy_timeout' => 5000,
                'journal_mode' => 'wal',
            ];
        }

        return array_filter([
            'driver' => $driver,
            'host' => env($prefix.'_DB_HOST', '127.0.0.1'),
            'port' => env($prefix.'_DB_PORT', ['pgsql' => '5432', 'sqlsrv' => '1433'][$driver] ?? '3306'),
            'database' => env($prefix.'_DB_DATABASE', $database),
            'username' => env($prefix.'_DB_USERNAME', $database),
            'password' => env($prefix.'_DB_PASSWORD', ''),
            'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8',
            'collation' => $driver === 'mysql' ? 'utf8mb4_unicode_ci' : null,
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => $driver === 'mysql' ? true : null,
            'search_path' => $driver === 'pgsql' ? 'public' : null,
            'sslmode' => $driver === 'pgsql' ? env($prefix.'_DB_SSLMODE', 'prefer') : null,
            'encrypt' => $driver === 'sqlsrv' ? env($prefix.'_DB_ENCRYPT', 'yes') : null,
            'trust_server_certificate' => $driver === 'sqlsrv' ? env($prefix.'_DB_TRUST_SERVER_CERTIFICATE', 'true') : null,
        ], fn ($v) => $v !== null);
    }
}
