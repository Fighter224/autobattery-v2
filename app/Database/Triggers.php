<?php

namespace App\Database;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use RuntimeException;

/**
 * The triggers of each system, kept in its own database. Two kinds:
 *
 * - update: a new row changes another table by itself (a stock movement changes the stock, a payment marks its invoice paid);
 * - refuse: a record that must never change or disappear is protected, also from someone typing SQL straight into the database.
 *
 * Every system can run on MySQL, PostgreSQL, SQL Server or SQLite. The first three write a trigger's steps once per row
 * (NEW and OLD); SQL Server gets all rows at once (inserted and deleted), so its steps are written separately.
 */
final class Triggers
{
    /** In front of every refusal, so the app can show the sentence after it (see App\Support\Act). */
    public const MARK = 'AUTOBATTERY: ';

    /**
     * update: [table, event, steps per row, steps for SQL Server]
     * refuse: [table, event, message, condition per row (null = always), the same for SQL Server]
     */
    public static function of(string $system): array
    {
        return match ($system) {
            'hq' => [
                'users_admin_follows_role_insert' => ['update', 'users', 'insert', ['update users set is_admin = (case when role = \'admin\' then {true} else {false} end) where id = NEW.id'],
                    ["update u set is_admin = case when u.role = 'admin' then 1 else 0 end from users u join inserted i on i.id = u.id"]],
                'users_admin_follows_role_update' => ['update', 'users', 'update', ['update users set is_admin = (case when role = \'admin\' then {true} else {false} end) where id = NEW.id'],
                    ["update u set is_admin = case when u.role = 'admin' then 1 else 0 end from users u join inserted i on i.id = u.id where u.is_admin <> case when u.role = 'admin' then 1 else 0 end"]],
                'users_keep_one_admin_update' => ['refuse', 'users', 'update', 'At least one active admin is needed. Make someone else an admin first.',
                    "OLD.role = 'admin' and OLD.active = {true} and (NEW.role <> 'admin' or NEW.active = {false})
                    and not exists (select 1 from users u where u.id <> OLD.id and u.role = 'admin' and u.active = {true})",
                    "exists (select 1 from deleted where role = 'admin' and active = 1) and not exists (select 1 from users where role = 'admin' and active = 1)"],
                'users_keep_one_admin_delete' => ['refuse', 'users', 'delete', 'At least one active admin is needed. Make someone else an admin first.',
                    "OLD.role = 'admin' and OLD.active = {true}
                    and not exists (select 1 from users u where u.id <> OLD.id and u.role = 'admin' and u.active = {true})",
                    "exists (select 1 from deleted where role = 'admin' and active = 1) and not exists (select 1 from users where role = 'admin' and active = 1)"],
            ],
            'procurement' => [
                // Good units arrived: the order becomes partly received, or received once every line is complete.
                'purchase_order_lines_update_order' => ['update', 'purchase_order_lines', 'update', [
                    "update purchase_orders set status = (case when exists (
                        select 1 from purchase_order_lines l where l.purchase_order_id = NEW.purchase_order_id and l.received_qty < l.ordered_qty
                    ) then 'partially_received' else 'received' end), updated_at = coalesce(NEW.updated_at, current_timestamp)
                    where id = NEW.purchase_order_id and status in ('ordered', 'partially_received') and NEW.received_qty <> OLD.received_qty",
                ], [
                    "update o set status = case when exists (
                        select 1 from purchase_order_lines l where l.purchase_order_id = o.id and l.received_qty < l.ordered_qty
                    ) then 'partially_received' else 'received' end, updated_at = coalesce(x.at, current_timestamp)
                    from purchase_orders o join (
                        select i.purchase_order_id, max(i.updated_at) as at from inserted i join deleted d on d.id = i.id
                        where i.received_qty <> d.received_qty group by i.purchase_order_id
                    ) x on x.purchase_order_id = o.id where o.status in ('ordered', 'partially_received')",
                ]],
                ...self::locked('receipts', ['receipt_number', 'purchase_order_id', 'total_cost'], 'A goods received note'),
            ],
            'inventory' => [
                // A stock movement changes the stock of its battery at its location, and the average cost when goods come in.
                'stock_movements_update_stock' => ['update', 'stock_movements', 'insert', [
                    'insert into stock_balances (id, location_ref, product_id, on_hand, avg_cost, reorder_level, version, created_at, updated_at)
                    select {uuid}, NEW.location_ref, p.id, 0, 0, 0, 1, coalesce(NEW.created_at, current_timestamp), coalesce(NEW.created_at, current_timestamp)
                    from products p where p.id = NEW.product_id and not exists (
                        select 1 from stock_balances b where b.location_ref = NEW.location_ref and b.product_id = NEW.product_id)',
                    // avg_cost before on_hand: MySQL uses the new value of a column in the lines after it.
                    'update stock_balances set avg_cost = (case when NEW.quantity > 0 and NEW.unit_cost is not null then
                        round(((case when on_hand > 0 then on_hand else 0 end) * avg_cost + NEW.quantity * NEW.unit_cost) * 1.0
                            / ((case when on_hand > 0 then on_hand else 0 end) + NEW.quantity), 4) else avg_cost end),
                        on_hand = on_hand + NEW.quantity, version = version + 1, updated_at = coalesce(NEW.created_at, current_timestamp)
                    where location_ref = NEW.location_ref and product_id = NEW.product_id',
                ], [
                    'insert into stock_balances (id, location_ref, product_id, on_hand, avg_cost, reorder_level, version, created_at, updated_at)
                    select newid(), i.location_ref, i.product_id, 0, 0, 0, 1, coalesce(max(i.created_at), current_timestamp), coalesce(max(i.created_at), current_timestamp)
                    from inserted i where not exists (
                        select 1 from stock_balances b where b.location_ref = i.location_ref and b.product_id = i.product_id)
                    group by i.location_ref, i.product_id',
                    'update b set avg_cost = case when m.goods > 0 then
                        round(((case when b.on_hand > 0 then b.on_hand else 0 end) * b.avg_cost + m.cost) * 1.0
                            / ((case when b.on_hand > 0 then b.on_hand else 0 end) + m.goods), 4) else b.avg_cost end,
                        on_hand = b.on_hand + m.quantity, version = b.version + 1, updated_at = coalesce(m.at, current_timestamp)
                    from stock_balances b join (
                        select location_ref, product_id, sum(quantity) as quantity, max(created_at) as at,
                            sum(case when quantity > 0 and unit_cost is not null then quantity else 0 end) as goods,
                            sum(case when quantity > 0 and unit_cost is not null then quantity * unit_cost else 0 end) as cost
                        from inserted group by location_ref, product_id
                    ) m on m.location_ref = b.location_ref and m.product_id = b.product_id',
                ]],
                ...self::locked('stock_movements', ['location_ref', 'product_id', 'movement_type', 'quantity'], 'A stock movement'),
            ],
            'sales' => [
                // payment_status before paid_total, for MySQL as above.
                'payments_update_invoice' => ['update', 'payments', 'insert', [
                    "update invoices set payment_status = (case when paid_total + NEW.amount >= net_total then 'paid' else 'partial' end),
                        paid_total = paid_total + NEW.amount, updated_at = coalesce(NEW.created_at, current_timestamp)
                    where id = NEW.invoice_id",
                ], [
                    "update i set payment_status = case when i.paid_total + p.amount >= i.net_total then 'paid' else 'partial' end,
                        paid_total = i.paid_total + p.amount, updated_at = coalesce(p.at, current_timestamp)
                    from invoices i join (select invoice_id, sum(amount) as amount, max(created_at) as at from inserted group by invoice_id) p on p.invoice_id = i.id",
                ]],
                ...self::locked('payments', ['invoice_id', 'amount', 'method'], 'A payment'),
            ],
            'accounting' => [
                'supplier_payments_update_bill' => ['update', 'supplier_payments', 'insert', [
                    "update supplier_bills set status = (case when paid_amount + NEW.amount >= amount then 'paid' else 'partial' end),
                        paid_amount = paid_amount + NEW.amount, updated_at = coalesce(NEW.created_at, current_timestamp)
                    where id = NEW.supplier_bill_id",
                ], [
                    "update b set status = case when b.paid_amount + p.amount >= b.amount then 'paid' else 'partial' end,
                        paid_amount = b.paid_amount + p.amount, updated_at = coalesce(p.at, current_timestamp)
                    from supplier_bills b join (select supplier_bill_id, sum(amount) as amount, max(created_at) as at from inserted group by supplier_bill_id) p on p.supplier_bill_id = b.id",
                ]],
                ...self::locked('supplier_payments', ['supplier_bill_id', 'amount', 'method'], 'A supplier payment'),
            ],
            default => throw new InvalidArgumentException("Unknown system $system"),
        };
    }

    /** Records that stay as they were saved: they cannot be deleted, and these columns cannot change. */
    private static function locked(string $table, array $columns, string $what): array
    {
        $differs = fn (string $new, string $old) => implode(' or ', array_map(fn ($c) => "$new.$c <> $old.$c", $columns));

        return [
            "{$table}_no_change" => ['refuse', $table, 'update', "$what cannot be changed after it is saved.", $differs('NEW', 'OLD'),
                'exists (select 1 from inserted i join deleted d on d.id = i.id where '.$differs('i', 'd').')'],
            "{$table}_no_delete" => ['refuse', $table, 'delete', "$what cannot be deleted.", null, 'exists (select 1 from deleted)'],
        ];
    }

    /** Makes the system's triggers, replacing older versions of them. */
    public static function create(Connection $db, string $system): void
    {
        self::drop($db, $system);
        foreach (self::of($system) as $name => $trigger) {
            foreach (self::compile($db->getDriverName(), $name, $trigger) as $sql) {
                $db->unprepared($sql);
            }
        }
    }

    public static function drop(Connection $db, string $system): void
    {
        foreach (self::of($system) as $name => [, $table]) {
            $db->unprepared(match ($db->getDriverName()) {
                'pgsql' => "drop trigger if exists $name on $table",
                default => "drop trigger if exists $name",
            });
        }
    }

    /**
     * Runs $do without the triggers, for putting back a backup or loading the example: those rows already have the triggers'
     * results in them. Call it inside a transaction, so nobody else ever works without the triggers.
     */
    public static function quietly(Connection $db, string $system, callable $do): mixed
    {
        switch ($db->getDriverName()) {
            case 'sqlite': // has no session settings; removing and making triggers is part of the transaction
                self::drop($db, $system);
                $result = $do();
                self::create($db, $system);

                return $result;
            case 'pgsql': // local: ends with the transaction, also when it fails
                $db->unprepared("select set_config('autobattery.quiet', 'on', true)");
                $result = $do();
                $db->unprepared("select set_config('autobattery.quiet', '', true)");

                return $result;
            default:
                [$on, $off] = self::quietStatements($db->getDriverName());
                $db->unprepared($on);
                try {
                    return $do();
                } finally {
                    $db->unprepared($off);
                }
        }
    }

    /** @return array{0: string, 1: string} for the .sql files: triggers off and on again for this connection */
    public static function quietStatements(string $driver): array
    {
        return match ($driver) {
            'pgsql' => ["select set_config('autobattery.quiet', 'on', false)", "select set_config('autobattery.quiet', '', false)"],
            'sqlsrv' => ["exec sp_set_session_context N'autobattery_quiet', 1", "exec sp_set_session_context N'autobattery_quiet', null"],
            default => ['set @autobattery_quiet = 1', 'set @autobattery_quiet = null'],
        };
    }

    /** After a row was saved whose trigger should have done the rest: stops, and so undoes everything, when it did not. */
    public static function expect(bool $done, string $system): void
    {
        if (! $done) {
            throw new RuntimeException("A trigger is missing in the $system database, so nothing was saved. Run: php artisan autobattery:install");
        }
    }

    /** @return list<string> the statements that make one trigger */
    private static function compile(string $driver, string $name, array $trigger): array
    {
        [$kind, $table, $event] = $trigger;
        $words = ['{true}' => $driver === 'pgsql' ? 'true' : '1', '{false}' => $driver === 'pgsql' ? 'false' : '0', '{uuid}' => match ($driver) {
            'pgsql' => 'gen_random_uuid()',
            'mysql', 'mariadb' => 'uuid()',
            default => "lower(hex(randomblob(4)) || '-' || hex(randomblob(2)) || '-4' || substr(hex(randomblob(2)), 2) || '-a' || substr(hex(randomblob(2)), 2) || '-' || hex(randomblob(6)))",
        }];
        $say = fn (?string $sql) => $sql === null ? null : strtr($sql, $words);
        $steps = $kind === 'update' ? implode(";\n    ", $driver === 'sqlsrv' ? $trigger[4] : array_map($say, $trigger[3])).';' : null;
        $message = $kind === 'refuse' ? str_replace("'", "''", self::MARK.$trigger[3]) : null;
        $when = $kind === 'refuse' ? $say($trigger[4]) : null;

        switch ($driver) {
            case 'sqlsrv':
                $body = $steps ?? "if {$trigger[5]}\n        throw 51000, '$message', 1;";

                return ["create trigger $name on $table after $event as\nbegin\n    set nocount on;\n    if session_context(N'autobattery_quiet') is not null return;\n    $body\nend"];
            case 'pgsql':
                // A refusal, and HQ's admin flag, must not run again for the row the trigger itself changes: pg_trigger_depth.
                $time = $steps ? 'after' : 'before';
                $give = $event === 'delete' ? 'old' : 'new';
                $body = $steps ?? 'if '.($when ?? 'true')." then\n        raise exception '$message';\n    end if;";

                return [
                    "create or replace function {$name}() returns trigger language plpgsql as \$\$\nbegin\n    if current_setting('autobattery.quiet', true) = 'on' or pg_trigger_depth() > 1 then\n        return $give;\n    end if;\n    $body\n    return $give;\nend \$\$",
                    "create trigger $name $time $event on $table for each row execute function {$name}()",
                ];
            case 'sqlite':
                return [$steps
                    ? "create trigger $name after $event on $table for each row\nbegin\n    $steps\nend"
                    : "create trigger $name before $event on $table for each row".($when ? " when $when" : '')."\nbegin\n    select raise(abort, '$message');\nend"];
            default: // MySQL, MariaDB
                if ($table === 'users' && $steps) { // MySQL does not let a trigger update its own table: change the row before it is saved
                    return ["create trigger $name before $event on $table for each row\nbegin\n    set NEW.is_admin = (NEW.role = 'admin');\nend"];
                }
                $body = $steps ? "if @autobattery_quiet is null then\n    $steps\n    end if;"
                    : 'if @autobattery_quiet is null'.($when ? " and ($when)" : '')." then\n        signal sqlstate '45000' set message_text = '$message';\n    end if;";

                return ["create trigger $name ".($steps ? 'after' : 'before')." $event on $table for each row\nbegin\n    $body\nend"];
        }
    }
}
