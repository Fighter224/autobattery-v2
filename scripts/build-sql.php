<?php

/**
 * Builds database/sql/{mysql,postgresql,sqlserver}/<system>.sql from the migrations and the starter data,
 * without needing a database server: every statement is compiled by Laravel in "pretend" mode.
 *
 *   php scripts/build-sql.php
 */

use App\Support\Connections;
use App\Support\Systems;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$root = dirname(__DIR__);

// Every system's starting login has the password autobattery123. Change it after the first login.
$loginHash = '$2y$12$NO5ut0VtTUTTrPIq.q1jOOC6lq5G/W52qy5XTUtqCMmQHMqBLVWCe';

// system => [connection, migrations folder, starter folder, login name, login email, bcrypt hash]
$systems = [];
foreach (['hq' => 'HQ', 'procurement' => 'Procurement', 'inventory' => 'Inventory', 'sales' => 'Sales', 'accounting' => 'Accounting'] as $key => $label) {
    $systems[$key] = [$key, $key, $key, "$label admin", "$key@gmail.com", $loginHash];
}
// Starting data, in insert order.
$starterOrder = ['locations', 'products', 'warranties'];
$drivers = ['mysql' => 'mysql', 'postgresql' => 'pgsql', 'sqlserver' => 'sqlsrv'];

// Capture each statement with its original placeholders and values (pretend mode's own log already
// has the values filled in using the stand-in PDO's quoting, which is not right for MySQL or SQL Server).
$captured = [];
DB::listen(function ($event) use (&$captured) {
    $captured[] = ['query' => $event->sql, 'bindings' => $event->bindings];
});

$frameworkMigrations = glob($root.'/database/migrations/*.php');
sort($frameworkMigrations);

foreach ($drivers as $folder => $driver) {
    foreach ($systems as $system => [$connection, $migrationDir, $starterDir, $loginName, $loginEmail, $hash]) {
        // Point the system's connection at this driver; the PDO is never opened.
        config(["database.connections.$connection" => Connections::for(strtoupper($system), $driver, "autobattery_$system", false), 'database.default' => $connection]);
        DB::purge($connection);
        /** @var Connection $db */
        $db = DB::connection($connection);
        // A stand-in PDO: Laravel only uses it here to quote values while logging; nothing is executed.
        $fake = new PDO('sqlite::memory:');
        $db->setPdo($fake)->setReadPdo($fake);

        $files = array_merge($frameworkMigrations, glob($root."/database/migrations/$migrationDir/*.php"));
        $now = '2026-12-10 09:00:00';
        $captured = [];
        $db->pretend(function (Connection $db) use ($files, $root, $starterDir, $starterOrder, $system, $connection, $loginName, $loginEmail, $hash, $now) {
            $repository = app('migration.repository');
            $repository->setSource($connection);
            $repository->createRepository();
            foreach ($files as $file) {
                (require $file)->up();
            }
            $batch = 1;
            foreach ($files as $file) {
                $db->table('migrations')->insert(['migration' => basename($file, '.php'), 'batch' => $batch]);
            }
            foreach ($starterOrder as $table) {
                $path = "$root/database/starter/$starterDir/$table.json";
                if (! is_file($path)) {
                    continue;
                }
                foreach (array_chunk(json_decode(file_get_contents($path), true), 50) as $rows) {
                    $db->table($table)->insert($rows);
                }
            }
            // Only HQ has users: its own admin and a first login for each of the other systems.
            if ($system === 'hq') {
                foreach (['hq' => 'c43492ee-0da3-4936-b6ba-79a5fbc66a5f', 'procurement' => 'a1f6e0c2-5d0b-4c55-9d3e-0c6f4e1b7a01', 'inventory' => 'a1f6e0c2-5d0b-4c55-9d3e-0c6f4e1b7a02',
                    'sales' => 'a1f6e0c2-5d0b-4c55-9d3e-0c6f4e1b7a03', 'accounting' => 'a1f6e0c2-5d0b-4c55-9d3e-0c6f4e1b7a04'] as $name => $uuid) {
                    $db->table('users')->insert(['name' => Systems::label($name).' admin', 'email' => "$name@gmail.com", 'password' => $hash, 'is_admin' => true,
                        'role' => 'admin', 'active' => true, 'staff_uuid' => $uuid, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        });

        $sql = [];
        foreach ($captured as $q) {
            if (str_starts_with($q['query'], 'select')) {
                continue; // a migration looking at the database, not a change
            }
            $one = rtrim(interpolate($db, $q['query'], $q['bindings']), ';');
            // A trigger or procedure has ; inside it: tell the MySQL client where it really ends.
            $sql[] = $driver === 'mysql' && preg_match('/^create (trigger|procedure) /', $one) ? "DELIMITER $$\n$one$$\nDELIMITER ;" : $one.';';
        }
        $sep = $driver === 'sqlsrv' ? "\nGO\n\n" : "\n\n";
        $header = '-- AutoBattery: '.Systems::label($system).' for '.match ($driver) {
            'mysql' => 'MySQL', 'pgsql' => 'PostgreSQL', 'sqlsrv' => 'SQL Server'
        }."\n-- Generated by scripts/build-sql.php from the migrations and database/starter. Do not edit by hand.\n"
            ."-- Import into an EMPTY database. Login: $loginEmail password autobattery123 (kept in HQ's database), change it after the first login.\n\n";
        $prefix = match ($driver) {
            'mysql' => "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n",
            'sqlsrv' => "SET NOCOUNT ON;\nSET ANSI_NULLS ON;\nSET QUOTED_IDENTIFIER ON;\nGO\n\n",
            default => '',
        };
        $suffix = $driver === 'mysql' ? "\n\nSET FOREIGN_KEY_CHECKS = 1;\n" : ($driver === 'sqlsrv' ? "\nGO\n" : "\n");
        @mkdir("$root/database/sql/$folder", 0777, true);
        file_put_contents("$root/database/sql/$folder/$system.sql", $header.$prefix.implode($sep, $sql).$suffix);
        echo "database/sql/$folder/$system.sql  ".count($sql)." statements\n";
    }
}

function interpolate(Connection $db, string $query, array $bindings): string
{
    $driver = $db->getDriverName();
    $parts = explode('?', $query);
    if (count($parts) !== count($bindings) + 1) {
        throw new RuntimeException('Placeholder count does not match bindings in: '.$query);
    }
    $query = array_shift($parts);
    foreach ($bindings as $i => $value) {
        $literal = match (true) {
            $value === null => 'NULL',
            is_bool($value) => $driver === 'pgsql' ? ($value ? 'true' : 'false') : ($value ? '1' : '0'),
            is_int($value), is_float($value) => (string) $value,
            default => ($driver === 'sqlsrv' ? 'N' : '')."'".str_replace(
                $driver === 'mysql' ? ['\\', "'"] : ["'"],
                $driver === 'mysql' ? ['\\\\', "''"] : ["''"],
                (string) $value
            )."'",
        };
        $query .= $literal.$parts[$i];
    }

    return $query;
}
