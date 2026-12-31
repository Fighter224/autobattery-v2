<?php

// Waits for each system's database server, then makes its database and its own database user if they are missing.
// The server's admin (<DRIVER>_ADMIN) is only used here. The app signs in as the system's own user, who can open that one
// database and nothing else. Reads the same <SYSTEM>_DB_* settings as the app. Safe to run at every start.

$systems = ['HQ' => 'pgsql', 'PROCUREMENT' => 'sqlsrv', 'INVENTORY' => 'mysql', 'SALES' => 'mysql', 'ACCOUNTING' => 'pgsql'];

$only = array_slice($argv, 1); // for example: php docker/prepare-databases.php SALES
$tries = (int) (getenv('DB_WAIT_TRIES') ?: 60);

foreach ($systems as $prefix => $default) {
    if ($only !== [] && ! in_array($prefix, $only, true)) {
        continue;
    }
    $driver = getenv("{$prefix}_DB_DRIVER") ?: $default;
    if ($driver === 'sqlite') {
        continue;
    }
    $host = getenv("{$prefix}_DB_HOST");
    $port = getenv("{$prefix}_DB_PORT");
    $name = getenv("{$prefix}_DB_DATABASE");
    $user = getenv("{$prefix}_DB_USERNAME");
    $pass = getenv("{$prefix}_DB_PASSWORD");
    $admin = getenv(strtoupper($driver).'_ADMIN') ?: $user;
    $adminPass = getenv(strtoupper($driver).'_ADMIN_PASSWORD') ?: $pass;
    foreach ([$name, $user] as $word) {
        if (! preg_match('/^[A-Za-z0-9_]+$/', (string) $word)) {
            fwrite(STDERR, "$prefix: use only letters, numbers and _ in the database and user names.\n");
            exit(1);
        }
    }
    $dsn = fn (?string $db) => match ($driver) {
        'pgsql' => "pgsql:host=$host;port=$port;dbname=".($db ?? 'postgres'),
        'mysql' => "mysql:host=$host;port=$port".($db ? ";dbname=$db" : ''),
        'sqlsrv' => "sqlsrv:Server=$host,$port;TrustServerCertificate=1".($db ? ";Database=$db" : ''),
    };
    $open = fn (?string $db) => new PDO($dsn($db), $admin, $adminPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    for ($try = 1; ; $try++) {
        try {
            $pdo = $open(null);
            break;
        } catch (PDOException $e) {
            if ($try >= $tries) {
                fwrite(STDERR, "$prefix database server at $host:$port is not answering: {$e->getMessage()}\n");
                exit(1);
            }
            echo "Waiting for the $prefix database server ($host)...\n";
            sleep(3);
        }
    }
    $has = function (string $sql, string $value) use ($pdo): bool {
        $check = $pdo->prepare($sql);
        $check->execute([$value]);

        return (bool) $check->fetchColumn();
    };
    [$exists, $create] = match ($driver) {
        'pgsql' => ['SELECT 1 FROM pg_database WHERE datname = ?', "CREATE DATABASE \"$name\""],
        'mysql' => ['SELECT 1 FROM information_schema.schemata WHERE schema_name = ?', "CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"],
        'sqlsrv' => ['SELECT 1 FROM sys.databases WHERE name = ?', "CREATE DATABASE [$name]"],
    };
    if (! $has($exists, $name)) {
        $pdo->exec($create);
        echo "Created database $name ($driver) for $prefix\n";
    }
    if ($user === $admin) {
        continue; // no user of its own is set
    }

    $secret = $pdo->quote($pass);
    if ($driver === 'pgsql') {
        $pdo->exec(($has('SELECT 1 FROM pg_roles WHERE rolname = ?', $user) ? 'ALTER' : 'CREATE')." ROLE \"$user\" LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD $secret");
        $pdo->exec("REVOKE ALL ON DATABASE \"$name\" FROM PUBLIC"); // otherwise every user of the server may open it
        $pdo->exec("GRANT ALL ON DATABASE \"$name\" TO \"$user\"");
        // Tables made earlier by the admin become the system's own, so it can change them in updates.
        $db = $open($name);
        $db->exec("ALTER SCHEMA public OWNER TO \"$user\"");
        $things = $db->query("SELECT CASE c.relkind WHEN 'S' THEN 'SEQUENCE' WHEN 'v' THEN 'VIEW' ELSE 'TABLE' END || ' ' || c.oid::regclass
            FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace JOIN pg_roles r ON r.oid = c.relowner
            WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'S', 'v') AND r.rolname <> ".$db->quote($user)."
            AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.objid = c.oid AND d.deptype IN ('a', 'i') AND c.relkind = 'S')
            UNION ALL SELECT 'ROUTINE ' || p.oid::regprocedure FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace JOIN pg_roles r ON r.oid = p.proowner
            WHERE n.nspname = 'public' AND r.rolname <> ".$db->quote($user))->fetchAll(PDO::FETCH_COLUMN);
        foreach ($things as $thing) {
            $db->exec("ALTER $thing OWNER TO \"$user\"");
        }
    } elseif ($driver === 'mysql') {
        $pdo->exec("CREATE USER IF NOT EXISTS '$user'@'%' IDENTIFIED BY $secret");
        $pdo->exec("ALTER USER '$user'@'%' IDENTIFIED BY $secret");
        // _ means "any letter" in a GRANT, so it is escaped.
        $pdo->exec('GRANT ALL PRIVILEGES ON `'.str_replace('_', '\\_', $name)."`.* TO '$user'@'%'");
    } else {
        $pdo->exec($has('SELECT 1 FROM sys.server_principals WHERE name = ?', $user) ? "ALTER LOGIN [$user] WITH PASSWORD = $secret" : "CREATE LOGIN [$user] WITH PASSWORD = $secret");
        $db = $open($name);
        $db->exec("IF USER_ID('$user') IS NULL CREATE USER [$user] FOR LOGIN [$user]");
        $db->exec("ALTER ROLE db_owner ADD MEMBER [$user]");
    }
}
