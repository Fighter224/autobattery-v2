# What each system's database does by itself

Made by `php artisan autobattery:install`. The code is in `app/Database/Triggers.php` and `app/Database/Procedures.php`; the finished SQL for each
database is in `database/sql/{mysql,postgresql,sqlserver}/`. No tables were added.

SQLite runs the triggers too, but has no stored procedures: there the Report page runs the same query directly.

## HQ (PostgreSQL)

### Triggers

| Trigger | When | What it does |
|---|---|---|
| `users_admin_follows_role_insert` | insert on `users` | `is_admin` follows the role |
| `users_admin_follows_role_update` | update on `users` | `is_admin` follows the role |
| `users_keep_one_admin_update` | update on `users` | Refuses: "At least one active admin is needed. Make someone else an admin first." |
| `users_keep_one_admin_delete` | delete on `users` | Refuses: "At least one active admin is needed. Make someone else an admin first." |

### Stored procedure `hq_staff_report`

Every active location (`LEFT JOIN`, so also those without staff), its active staff by role, and its share of all staff.

```sql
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
```

Run it by hand (between `begin;` and `commit;`): `call hq_staff_report(null, 'report'); fetch all from report;`

## Procurement (SQL Server)

### Triggers

| Trigger | When | What it does |
|---|---|---|
| `purchase_order_lines_update_order` | update on `purchase_order_lines` | Order status becomes partly received, or received when every line is complete |
| `receipts_no_change` | update on `receipts` | Refuses: "A goods received note cannot be changed after it is saved." |
| `receipts_no_delete` | delete on `receipts` | Refuses: "A goods received note cannot be deleted." |

### Stored procedure `procurement_supplier_report`

Suppliers whose goods arrived in the period: orders, deliveries, amount bought, defective amount and share of all buying.

```sql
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
```

Run it by hand: `exec procurement_supplier_report '2026-12-01', '2027-01-01';`

The second date is the day after the last one.

## Inventory (MySQL)

### Triggers

| Trigger | When | What it does |
|---|---|---|
| `stock_movements_update_stock` | insert on `stock_movements` | Changes `stock_balances`: units on hand and average cost |
| `stock_movements_no_change` | update on `stock_movements` | Refuses: "A stock movement cannot be changed after it is saved." |
| `stock_movements_no_delete` | delete on `stock_movements` | Refuses: "A stock movement cannot be deleted." |

### Stored procedure `inventory_stock_report`

Every battery that has a stock record: received and sold in the period, on hand now, and its value.

```sql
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
```

Run it by hand: `call inventory_stock_report('2026-12-01', '2027-01-01', null);`

The second date is the day after the last one.

## Sales (MySQL)

### Triggers

| Trigger | When | What it does |
|---|---|---|
| `payments_update_invoice` | insert on `payments` | Adds to the invoice's `paid_total` and sets its payment status |
| `payments_no_change` | update on `payments` | Refuses: "A payment cannot be changed after it is saved." |
| `payments_no_delete` | delete on `payments` | Refuses: "A payment cannot be deleted." |

### Stored procedure `sales_battery_report`

Every battery sold in the period: units, invoices, customers, units with warranty, sales and share of all sales.

```sql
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
```

Run it by hand: `call sales_battery_report('2026-12-01', '2027-01-01', null);`

The second date is the day after the last one.

## Accounting (PostgreSQL)

### Triggers

| Trigger | When | What it does |
|---|---|---|
| `supplier_payments_update_bill` | insert on `supplier_payments` | Adds to the bill's `paid_amount` and sets its status |
| `supplier_payments_no_change` | update on `supplier_payments` | Refuses: "A supplier payment cannot be changed after it is saved." |
| `supplier_payments_no_delete` | delete on `supplier_payments` | Refuses: "A supplier payment cannot be deleted." |

### Stored procedure `accounting_supplier_report`

Suppliers with bills dated in the period: billed, paid, still owed, overdue and the last payment.

```sql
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
```

Run it by hand (between `begin;` and `commit;`): `call accounting_supplier_report('2026-12-01', '2027-01-01', current_date, 'report'); fetch all from report;`

The second date is the day after the last one.

## Security

| | How |
|---|---|
| A database user for each system | `docker/prepare-databases.php`: it can open its own database only, and is not a server admin. Database servers only; SQLite has no users |
| Protected records | The refusing triggers above, also against SQL typed straight into the database |
| Encrypted backups | AES-256, key from `BACKUP_KEY` or `LINK_TOKEN` (`app/Backup/Seal.php`). **Keep a copy of the key: without it a backup cannot be opened** |
| Passwords | Kept only at HQ, hashed with bcrypt |
| Access by role and branch | `Systems::roles`, `Staff`; five sign-in tries a minute |
| Between systems | Every request needs the shared `LINK_TOKEN` |
| Sessions and errors | Sessions are encrypted; with `APP_DEBUG=false` error pages show no technical details |
