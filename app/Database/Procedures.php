<?php

namespace App\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * One stored procedure per system, behind its Report page. Each joins that system's tables and has a query inside the query.
 * {name} is a value given to the procedure. SQLite has no stored procedures, so there the same query is run directly.
 */
final class Procedures
{
    /** system => [procedure, its values and their types, query] */
    public static function of(string $system): array
    {
        return match ($system) {
            // Who works where: every active location, with its active staff, their roles and its share of all placed staff.
            'hq' => ['hq_staff_report', ['p_type' => 'text'], <<<'SQL'
                select l.code, l.name, l.city, l.location_type,
                    count(u.id) as staff,
                    sum(case when u.role in ('admin', 'manager') then 1 else 0 end) as managers,
                    sum(case when u.role = 'storekeeper' then 1 else 0 end) as storekeepers,
                    sum(case when u.role = 'cashier' then 1 else 0 end) as cashiers,
                    sum(case when u.role = 'accountant' then 1 else 0 end) as accountants,
                    count(u.id) * 100.0 / nullif((select count(*) from users a where a.active = {true} and a.location_id is not null), 0) as share
                from locations l
                left join users u on u.location_id = l.id and u.active = {true}
                where l.active = {true} and ({p_type} is null or l.location_type = {p_type})
                group by l.id, l.code, l.name, l.city, l.location_type
                order by count(u.id) desc, l.code
                SQL],

            // What was bought from each supplier, by the date the goods arrived.
            'procurement' => ['procurement_supplier_report', ['p_from' => 'date', 'p_to' => 'date'], <<<'SQL'
                select s.name,
                    count(distinct o.id) as orders,
                    count(r.id) as deliveries,
                    sum(r.total_cost) as bought,
                    sum(r.defective_cost) as defective,
                    (select count(*) from supplier_products sp where sp.supplier_id = s.id and sp.active = {true}) as batteries,
                    sum(r.total_cost) * 100.0 / nullif((select sum(a.total_cost) from receipts a
                        where a.status = 'posted' and a.received_at >= {p_from} and a.received_at < {p_to}), 0) as share
                from suppliers s
                join purchase_orders o on o.supplier_id = s.id
                join receipts r on r.purchase_order_id = o.id
                where r.status = 'posted' and r.received_at >= {p_from} and r.received_at < {p_to}
                group by s.id, s.name
                order by sum(r.total_cost) desc, s.name
                SQL],

            // Every battery: the stock now, and what came in and was sold in the period.
            'inventory' => ['inventory_stock_report', ['p_from' => 'date', 'p_to' => 'date', 'p_location' => 'id'], <<<'SQL'
                select p.sku, p.name, p.brand,
                    sum(b.on_hand) as on_hand,
                    sum(case when b.on_hand > 0 then b.on_hand * b.avg_cost else 0 end) as stock_value,
                    coalesce((select sum(m.quantity) from stock_movements m
                        where m.product_id = p.id and m.movement_type = 'receipt' and m.occurred_at >= {p_from} and m.occurred_at < {p_to}
                        and ({p_location} is null or m.location_ref = {p_location})), 0) as received,
                    coalesce((select sum(0 - m.quantity) from stock_movements m
                        where m.product_id = p.id and m.movement_type in ('sale', 'return') and m.occurred_at >= {p_from} and m.occurred_at < {p_to}
                        and ({p_location} is null or m.location_ref = {p_location})), 0) as sold
                from products p
                join stock_balances b on b.product_id = p.id
                where ({p_location} is null or b.location_ref = {p_location})
                group by p.id, p.sku, p.name, p.brand
                order by sold desc, on_hand desc, p.sku
                SQL],

            // Best-selling batteries of issued and completed invoices.
            'sales' => ['sales_battery_report', ['p_from' => 'date', 'p_to' => 'date', 'p_location' => 'id'], <<<'SQL'
                select t.sku, max(t.description) as name,
                    sum(t.quantity) as units,
                    count(distinct i.id) as invoices,
                    count(distinct c.id) as customers,
                    sum(case when w.id is not null then t.quantity else 0 end) as with_warranty,
                    sum(t.net_amount) as sales,
                    sum(t.net_amount) * 100.0 / nullif((select sum(a.net_amount) from invoice_items a join invoices ai on ai.id = a.invoice_id
                        where ai.status in ('issued', 'completed') and ai.issued_at >= {p_from} and ai.issued_at < {p_to}
                        and ({p_location} is null or ai.location_ref = {p_location})), 0) as share
                from invoice_items t
                join invoices i on i.id = t.invoice_id
                join customers c on c.id = i.customer_id
                left join warranties w on w.id = t.warranty_id
                where i.status in ('issued', 'completed') and i.issued_at >= {p_from} and i.issued_at < {p_to}
                    and ({p_location} is null or i.location_ref = {p_location})
                group by t.sku
                order by units desc, sales desc, t.sku
                SQL],

            // What was billed by each supplier, paid, and is still owed. Payments are added up per bill first, so a bill never counts twice.
            'accounting' => ['accounting_supplier_report', ['p_from' => 'date', 'p_to' => 'date', 'p_today' => 'date'], <<<'SQL'
                select b.supplier_ref,
                    count(b.id) as bills,
                    sum(b.amount) as billed,
                    sum(coalesce(p.paid, 0)) as paid,
                    sum(b.amount - coalesce(p.paid, 0)) as owed,
                    sum(case when b.due_date < {p_today} then b.amount - coalesce(p.paid, 0) else 0 end) as overdue,
                    max(p.last_paid) as last_paid
                from supplier_bills b
                left join (
                    select supplier_bill_id, sum(amount) as paid, max(paid_at) as last_paid from supplier_payments group by supplier_bill_id
                ) p on p.supplier_bill_id = b.id
                where b.kind = 'goods' and b.status in ('unpaid', 'partial', 'paid') and b.bill_date >= {p_from} and b.bill_date < {p_to}
                group by b.supplier_ref
                order by owed desc, billed desc
                SQL],
        };
    }

    /** Makes the system's procedure, replacing an older version of it. Nothing on SQLite. */
    public static function create(Connection $db, string $system): void
    {
        [$name, $values, $query] = self::of($system);
        $driver = $db->getDriverName();
        $types = ['text' => 'varchar(40)', 'date' => 'date', 'id' => ['pgsql' => 'uuid', 'sqlsrv' => 'uniqueidentifier'][$driver] ?? 'char(36)'];
        if (in_array($driver, ['mysql', 'mariadb'], true)) { // the same as the tables, whatever the database's own setting is
            $types = ['text' => $types['text'].' character set utf8mb4 collate utf8mb4_unicode_ci', 'id' => $types['id'].' character set utf8mb4 collate utf8mb4_unicode_ci'] + $types;
        }
        $list = fn (string $before) => implode(', ', array_map(fn ($v, $type) => $before.$v.' '.$types[$type], array_keys($values), $values));
        $body = self::write($query, $driver, fn (string $v) => $driver === 'sqlsrv' ? "@$v" : $v);

        self::drop($db, $system);
        match ($driver) {
            'sqlite' => null,
            'sqlsrv' => $db->unprepared("create procedure $name {$list('@')} as\nbegin\n    set nocount on;\n$body;\nend"),
            // A PostgreSQL procedure gives its rows through a cursor.
            'pgsql' => $db->unprepared("create procedure $name({$list('in ')}, inout report refcursor) language plpgsql as \$\$\nbegin\n    open report for\n$body;\nend \$\$"),
            default => $db->unprepared("create procedure $name({$list('in ')}) reads sql data\nbegin\n$body;\nend"),
        };
    }

    public static function drop(Connection $db, string $system): void
    {
        if ($db->getDriverName() !== 'sqlite') {
            $db->unprepared('drop procedure if exists '.self::of($system)[0]);
        }
    }

    /** Runs the system's procedure. $given: a value for each of its names; dates as Y-m-d, p_to is the day after the last one. @return list<object> */
    public static function run(string $system, array $given): array
    {
        [$name, $values, $query] = self::of($system);
        $db = DB::connection($system);
        $given = array_map(fn ($v) => $given[$v] ?? null, array_combine(array_keys($values), array_keys($values)));
        $marks = implode(', ', array_fill(0, count($given), '?'));

        return match ($db->getDriverName()) {
            'sqlite' => $db->select(self::write($query, 'sqlite', fn (string $v) => ":$v"), $given),
            'sqlsrv' => $db->select('exec '.$name.' '.$marks, array_values($given)),
            'pgsql' => $db->transaction(function () use ($db, $name, $marks, $given) {
                $db->select("call $name($marks, 'report')", array_values($given));

                return $db->select('fetch all from report');
            }),
            default => $db->select("call $name($marks)", array_values($given)),
        };
    }

    private static function write(string $query, string $driver, callable $value): string
    {
        $query = strtr($query, ['{true}' => $driver === 'pgsql' ? 'true' : '1']);

        return preg_replace_callback('/\{(p_\w+)\}/', fn ($m) => $value($m[1]), $query);
    }
}
