<?php

/**
 * Builds database/sql/{mysql,postgresql,sqlserver}/demo/<system>.sql: the tables, logins and example business, ready to
 * import by hand. The tables come from database/sql/<database>/<system>.sql (run build-sql.php first); the rows come
 * from a SQLite copy of AutoBattery that has been filled by "php artisan autobattery:demo".
 *
 *   php scripts/build-demo-sql.php [folder with the five .sqlite files, default database/]
 *
 * Build all five together: records in one system point to records in the others.
 */
use App\Database\Triggers;

require __DIR__.'/../vendor/autoload.php';

$root = dirname(__DIR__);
$source = rtrim($argv[1] ?? "$root/database", '/');
$login = '/\b[a-z]+@gmail\.com$|@autobattery\.test$/';     // only made-up logins may end up in these files
$skip = ['migrations', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'backup_schedules'];
// backup_schedules: its migration adds the starting rows (install --demo would add them twice); without rows HQ uses the same times.

foreach (['mysql' => ['`', '`'], 'postgresql' => ['"', '"'], 'sqlserver' => ['[', ']']] as $engine => [$open, $close]) {
    $gap = $engine === 'sqlserver' ? "\nGO\n\n" : "\n\n";
    @mkdir("$root/database/sql/$engine/demo", 0777, true);
    foreach (['hq', 'procurement', 'inventory', 'sales', 'accounting'] as $system) {
        $db = new PDO("sqlite:$source/$system.sqlite", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        // The tables only: leave out the starting rows, the demo data already has them.
        $base = preg_split($engine === 'sqlserver' ? '/\nGO\n\s*/' : '/;\n\s*\n/', preg_replace('/\nGO\s*$/', '', rtrim(file_get_contents("$root/database/sql/$engine/$system.sql"))));
        $end = $engine === 'mysql' ? 'SET FOREIGN_KEY_CHECKS = 1' : null;
        $statements = array_values(array_filter(array_map(fn ($s) => preg_replace('/DELIMITER$/', 'DELIMITER ', rtrim(trim($s), ';')), $base),
            fn ($s) => $s !== '' && $s !== $end && (! str_starts_with($s, 'insert into') || preg_match('/^insert into .migrations/', $s))));
        $statements[0] = str_replace(['build-sql.php from the migrations and database/starter', 'Import into an EMPTY database. Login:'],
            ['build-demo-sql.php, with the example business', 'Import into an EMPTY database, and import all five systems. Login:'], $statements[0]);

        // The rows below already have the triggers' results in them, so the triggers wait until they are in.
        [$quiet, $again] = Triggers::quietStatements(['postgresql' => 'pgsql', 'sqlserver' => 'sqlsrv'][$engine] ?? $engine);
        $statements[] = $quiet;

        // Parents before children, in the order the tables were made; users last (HQ users point to locations).
        $tables = $db->query("select name from sqlite_master where type = 'table' and name not like 'sqlite%' order by rowid")->fetchAll(PDO::FETCH_COLUMN);
        $tables = array_values(array_diff($tables, $skip, ['users']));
        // A table changed by a later migration is made again by SQLite and so listed late: move each parent before its children.
        $sorted = $seen = [];
        $add = function (string $table) use (&$add, &$sorted, &$seen, $db, $tables) {
            if (isset($seen[$table])) {
                return;             // added already, or being added (a table pointing to itself)
            }
            $seen[$table] = true;
            foreach ($db->query("pragma foreign_key_list(\"$table\")")->fetchAll(PDO::FETCH_ASSOC) as $fk) {
                if (in_array($fk['table'], $tables, true)) {
                    $add($fk['table']);
                }
            }
            $sorted[] = $table;
        };
        array_map($add, $tables);
        $tables = $sorted;
        $rowsWritten = 0;
        foreach ([...$tables, ...($system === 'hq' ? ['users'] : [])] as $table) {
            $types = [];
            $autoId = false;
            foreach ($db->query("pragma table_info(\"$table\")") as $c) {
                $types[$c['name']] = strtolower($c['type']);
                $autoId = $autoId || ($c['name'] === 'id' && strtolower($c['type']) === 'integer');
            }
            $rows = $db->query("select * from \"$table\" order by ".($autoId ? 'id' : 'rowid'))->fetchAll(PDO::FETCH_ASSOC);
            if ($table === 'users') {
                foreach ($rows as $i => $row) {
                    if ($row['id'] !== $i + 1 || ! preg_match($login, $row['email']) || ! password_verify('autobattery123', $row['password'])) {
                        exit("$system: users must be a fresh demo (numbered from 1, demo logins only)\n");
                    }
                }
            }
            if ($autoId) {          // the database numbers these itself, from 1 in the same order
                unset($types['id']);
            }
            $columns = implode(', ', array_map(fn ($c) => $open.$c.$close, array_keys($types)));
            foreach (array_chunk($rows, 100) as $chunk) {
                $values = array_map(fn ($row) => '('.implode(', ', array_map(
                    fn ($c) => literal($row[$c], $types[$c], $c, $engine), array_keys($types))).')', $chunk);
                $statements[] = "insert into $open$table$close ($columns) values\n".implode(",\n", $values);
                $rowsWritten += count($chunk);
            }
        }
        $statements[] = $again;
        if ($end) {
            $statements[] = $end;
        }
        $file = "database/sql/$engine/demo/$system.sql";
        file_put_contents("$root/$file", implode(';'.$gap, $statements).';'.($engine === 'sqlserver' ? "\nGO\n" : "\n"));
        echo str_pad($file, 46)." $rowsWritten rows, ".round(filesize("$root/$file") / 1024)." KB\n";
    }
}

function literal(mixed $value, string $type, string $column, string $engine): string
{
    if ($value === null || $column === 'remember_token') {
        return 'NULL';
    }
    if ($type === 'tinyint(1)') {
        return $engine === 'postgresql' ? ($value ? 'true' : 'false') : ($value ? '1' : '0');
    }
    if (is_int($value) || is_float($value)) {
        return (string) $value;
    }
    $text = $type === 'date' ? substr($value, 0, 10) : $value;
    $text = str_replace($engine === 'mysql' ? ['\\', "'"] : ["'"], $engine === 'mysql' ? ['\\\\', "''"] : ["''"], $text);

    return ($engine === 'sqlserver' ? 'N' : '')."'$text'";
}
