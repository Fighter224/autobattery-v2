<?php

// Waits for each system's database server and creates its database if it is missing.
// Reads the same <SYSTEM>_DB_* settings as the app.

$systems = ['HQ' => 'pgsql', 'PROCUREMENT' => 'sqlsrv', 'INVENTORY' => 'mysql', 'SALES' => 'mysql', 'ACCOUNTING' => 'pgsql'];

foreach ($systems as $prefix => $default) {
    $driver = getenv("{$prefix}_DB_DRIVER") ?: $default;
    if ($driver === 'sqlite') {
        continue;
    }
    $host = getenv("{$prefix}_DB_HOST");
    $port = getenv("{$prefix}_DB_PORT");
    $name = getenv("{$prefix}_DB_DATABASE");
    $user = getenv("{$prefix}_DB_USERNAME");
    $pass = getenv("{$prefix}_DB_PASSWORD");
    [$dsn, $exists, $create] = match ($driver) {
        'pgsql' => ["pgsql:host=$host;port=$port;dbname=postgres", 'SELECT 1 FROM pg_database WHERE datname = ?', "CREATE DATABASE \"$name\""],
        'mysql' => ["mysql:host=$host;port=$port", 'SELECT 1 FROM information_schema.schemata WHERE schema_name = ?', "CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"],
        'sqlsrv' => ["sqlsrv:Server=$host,$port;TrustServerCertificate=1", 'SELECT 1 FROM sys.databases WHERE name = ?', "CREATE DATABASE [$name]"],
    };

    for ($try = 1; ; $try++) {
        try {
            $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            break;
        } catch (PDOException $e) {
            if ($try >= 60) {
                fwrite(STDERR, "$prefix database server at $host:$port is not answering: {$e->getMessage()}\n");
                exit(1);
            }
            echo "Waiting for the $prefix database server ($host)...\n";
            sleep(3);
        }
    }
    $check = $pdo->prepare($exists);
    $check->execute([$name]);
    if (! $check->fetchColumn()) {
        $pdo->exec($create);
        echo "Created database $name ($driver) for $prefix\n";
    }
}
