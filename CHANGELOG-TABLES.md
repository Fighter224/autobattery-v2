# Table changes — December 2026 update

Every table added or changed by this update, per system and database. The ERD drawings in `docs/erd/` have **not** been updated; use this file instead.

Each change is in its own migration, so the original `2026_12_10_100000_create_*_tables.php` files are unchanged.

| System | Database | Added tables | Changed tables |
|---|---|---|---|
| HQ | PostgreSQL | `backup_schedules` | — |
| Procurement | SQL Server | `supplier_products`, `notifications` | `receipts` |
| Inventory | MySQL | `deliveries`, `delivery_lines`, `notifications` | — |
| Sales | MySQL | `notifications` | `payments` |
| Accounting | PostgreSQL | `notifications` | `supplier_bills`, `supplier_payments`, `operating_expenses` |

## Removed: every copied table

Migration: `database/migrations/<system>/2026_12_31_120000_drop_copied_tables.php`, in Procurement, Inventory, Sales and Accounting.

| Removed table | Was a copy of | Now |
|---|---|---|
| `users`, `password_reset_tokens` | HQ's staff logins | HQ's API checks every sign-in. Only HQ has `users` |
| `link_references` | locations, products, suppliers, goods received notes, backup schedule | read from the owner's API when needed |
| `link_cursors` | when each copy was last refreshed | not needed |
| `incoming_orders`, `incoming_order_lines` (Inventory) | Procurement's `purchase_orders` and `purchase_order_lines` | read from Procurement when needed |
| `receipt_lines` (Procurement) | Inventory's `delivery_lines` | read from Inventory when needed. `receipts` (GRN) stays as in the ERD |

The last two rows are in their own migrations, `2026_12_31_130000_read_orders_from_procurement.php` (Inventory) and `2026_12_31_130000_drop_receipt_lines.php` (Procurement). `deliveries.incoming_order_id` is now `purchase_order_ref` and `delivery_lines.incoming_order_line_id` is now `purchase_order_line_ref`: the same ids, without a foreign key because the order is in another database. The sections about these three tables below describe how they were before.

Columns that say who did something (`created_by`, `recorded_by`, `submitted_by`, `approved_by`, `received_by`, `notifications.notifiable_id`) now hold the person's number **at HQ**. The migration changes the old numbers, matched by email.

Business tables go from **20 to 24**: `supplier_products`, `deliveries`, `delivery_lines` and `backup_schedules`. `notifications` (in four databases) is a framework table, like `link_outbox`, so it is not counted, the same as in the README.

---

## HQ

### `backup_schedules` (new)
Migration: `database/migrations/hq/2026_12_22_150000_create_backup_schedules_table.php`

When each system backs up and how long HQ keeps its backups. It is set on HQ's Backup & recovery page.

| Column | Type | Notes |
|---|---|---|
| `id` | big integer, auto | |
| `system` | string(20), unique | `procurement`, `inventory`, `sales`, `accounting`, `hq`, or `*` for the default for every system |
| `times` | text | JSON list of 1–4 times, `"HH:MM"`, sorted |
| `keep_days` | unsigned small integer, default 7 | Backups older than this are deleted (1–90) |
| `uses_default` | boolean, default true | true means the system follows the `*` row |
| `updated_by` | string(150), nullable | Who last changed it |
| `created_at`, `updated_at` | timestamps | |

It starts with once a day at 13:00, kept 7 days, for every system.

The other systems ask HQ for the schedule when they need it; they keep no copy.

---

## Procurement

### `supplier_products` (new)
Migration: `database/migrations/procurement/2026_12_22_110000_create_supplier_products_table.php`

Each supplier's price list: which batteries the supplier sells, and at what cost. Purchase order lines take their unit cost from it, so the cost is no longer typed by hand.

| Column | Type | Notes |
|---|---|---|
| `id` | uuid, primary key | |
| `supplier_id` | uuid, FK → `suppliers`, cascade on delete | |
| `product_ref` | uuid, indexed | Inventory product id. Different database, so no FK |
| `unit_cost` | decimal(14,2) | What the supplier charges |
| `active` | boolean, default true | false means it can no longer be ordered |
| `price_changed_at` | timestamp, nullable | When the cost was set or last changed |
| `created_at`, `updated_at` | timestamps | |

Unique: (`supplier_id`, `product_ref`).

`purchase_order_lines.unit_cost` keeps the same column, but it is now always filled from `supplier_products` when a line is created or its product changes. Orders already saved keep their cost.

### `receipt_lines` (added, then removed on 31 December)
Migration: `database/migrations/procurement/2026_12_22_120000_create_receipt_lines_table.php`

The lines of a goods received note (GRN): what Inventory counted for each product, good and defective.

| Column | Type | Notes |
|---|---|---|
| `id` | uuid, primary key | |
| `receipt_id` | uuid, FK → `receipts`, cascade on delete | |
| `purchase_order_line_id` | uuid, FK → `purchase_order_lines` | |
| `product_ref` | uuid | Inventory product id |
| `good_qty` | unsigned integer | Put into stock and billed |
| `defective_qty` | unsigned integer, default 0 | Not put into stock and not paid for. The supplier still owes them |
| `defect_reason` | string(255), nullable | For example Dead cell, Cracked case |
| `unit_cost` | decimal(14,2) | From the order line |
| `created_at`, `updated_at` | timestamps | |

Unique: (`receipt_id`, `purchase_order_line_id`).

### `receipts` (changed)
Migration: same as `receipt_lines`.

| Column | Change | Notes |
|---|---|---|
| `defective_cost` | **added**, decimal(14,2), default 0 | Value of the defective units |
| `received_by_name` | **added**, string(150), nullable | The Inventory staff member who received the goods |
| `total_cost` | meaning changed | Now the value of the **good** units only |
| `id` | meaning changed | Now the delivery id made by Inventory, so the same delivery arriving twice makes only one GRN |

`purchase_order_lines.received_qty` now counts good units only. Defective units stay owed, so the order stays "Partially received" until the replacements arrive or Procurement closes it.

### `notifications` (new)
See [Notifications](#notifications-procurement-inventory-sales-accounting).

---

## Inventory

Migration for all four tables: `database/migrations/inventory/2026_12_22_120000_create_incoming_orders_tables.php`

Receiving moved from Procurement to Inventory. These tables hold what each location is waiting for and what was received.

### `incoming_orders` (added, then removed on 31 December)
Purchase orders sent to a supplier, as Inventory receives them from Procurement (event `po.ordered`).

| Column | Type | Notes |
|---|---|---|
| `id` | uuid, primary key | Same as the Procurement purchase order id |
| `po_number` | string(60) | |
| `supplier_name` | string(150) | |
| `location_ref` | uuid | Where the goods are delivered |
| `status` | string(20), default `open` | `open`, `received` or `closed` |
| `ordered_at` | timestamp, nullable | |
| `expected_at` | date, nullable | |
| `closed_at` | timestamp, nullable | Set when Procurement closes or cancels the order (event `po.closed`) |
| `created_at`, `updated_at` | timestamps | |

Index: (`location_ref`, `status`).

### `incoming_order_lines` (added, then removed on 31 December)

| Column | Type | Notes |
|---|---|---|
| `id` | uuid, primary key | Same as the Procurement order line id |
| `incoming_order_id` | uuid, FK → `incoming_orders`, cascade on delete | |
| `product_id` | uuid, FK → `products` | |
| `ordered_qty` | unsigned integer | |
| `received_qty` | unsigned integer, default 0 | Good units only |
| `unit_cost` | decimal(14,2) | Cost of good units when they go into stock |
| `created_at`, `updated_at` | timestamps | |

### `deliveries` (new)
Each delivery received, which is the history of receiving.

| Column | Type | Notes |
|---|---|---|
| `id` | uuid, primary key | Made by Inventory and sent to Procurement as the delivery id |
| `incoming_order_id` | uuid, FK → `incoming_orders` | |
| `location_ref` | uuid | |
| `supplier_document` | string(100) | The supplier's delivery order or invoice number |
| `received_at` | timestamp, indexed | |
| `received_by` | string(150), nullable | Staff name |
| `created_at`, `updated_at` | timestamps | |

### `delivery_lines` (new)

| Column | Type | Notes |
|---|---|---|
| `id` | uuid, primary key | |
| `delivery_id` | uuid, FK → `deliveries`, cascade on delete | |
| `incoming_order_line_id` | uuid, FK → `incoming_order_lines` | |
| `product_id` | uuid, FK → `products` | |
| `good_qty` | unsigned integer | Put into stock |
| `defective_qty` | unsigned integer, default 0 | Never put into stock |
| `defect_reason` | string(255), nullable | Required when `defective_qty` > 0 |
| `unit_cost` | decimal(14,2) | |
| `created_at`, `updated_at` | timestamps | |

Unique: (`delivery_id`, `incoming_order_line_id`).

### `notifications` (new)
See [Notifications](#notifications-procurement-inventory-sales-accounting).

---

## Sales

### `payments` (changed)
Migration: `database/migrations/sales/2026_12_22_130000_add_proof_path_to_payments.php`

| Column | Change | Notes |
|---|---|---|
| `proof_path` | **added**, string(150), nullable | Picture of the payment (e-wallet screenshot, transfer receipt, card slip). Required in the form for e-wallet and bank transfer. Empty for cash and for older payments |
| `reference_no` | no type change | Now optional for e-wallet and bank transfer, and a warning appears when the same number was used before |

The picture is a file, kept in `storage/app/private/proofs/sales/...` with a copy at HQ. The database keeps only its path.

### `notifications` (new)
See [Notifications](#notifications-procurement-inventory-sales-accounting).

---

## Accounting

### `supplier_bills` (changed)
Migration: `database/migrations/accounting/2026_12_22_120000_add_kind_to_supplier_bills.php`

Bills for deliveries are now created automatically when Procurement reports goods received: one **goods bill** to pay. Until 31 December a **defect bill** was also kept as a record when anything was defective; these are no longer made, and old ones stay in the table but are not shown.

| Column | Change | Notes |
|---|---|---|
| `kind` | **added**, string(20), default `goods` | `goods` (to pay) or `defects` (old records only, no longer made or shown) |
| `status` | **type changed**: enum → string(20), default `unpaid` | Values: `unpaid`, `partial`, `paid`, `void`, and **`record`** on old defect bills. The allowed values are kept in `SupplierBill::STATUSES` |

How each database changes `status`:
- PostgreSQL: the `supplier_bills_status_check` constraint is dropped.
- SQL Server: the column's check constraint is found and dropped.
- SQLite and MySQL: the column becomes `string(20)`.

One bill per delivery is guaranteed by a fixed id (uuid5 of receipt id + kind), not a unique index. That way older bills typed by hand, which have no receipt, are not affected by SQL Server's NULL rule. (Accounting can no longer add bills by hand: every bill comes from a delivery.)

### `supplier_payments` (changed)
Migration: `database/migrations/accounting/2026_12_22_130000_add_proof_path_to_payments_and_expenses.php`

| Column | Change | Notes |
|---|---|---|
| `proof_path` | **added**, string(150), nullable | Optional picture of the transfer slip or cheque |

### `operating_expenses` (changed)
Migration: same as `supplier_payments`.

| Column | Change | Notes |
|---|---|---|
| `proof_path` | **added**, string(150), nullable | Optional receipt picture, shown to the approver |

### `notifications` (new)
See below.

---

## Notifications (Procurement, Inventory, Sales, Accounting)
Migrations: `database/migrations/{procurement,inventory,sales,accounting}/2026_12_22_140000_create_notifications_table.php`

The messages in the bell at the top of each page. HQ has no bell and no table.

| Column | Type | Notes |
|---|---|---|
| `id` | uuid, primary key | uuid5 of (system, message key, user), so the same message is never saved twice |
| `type` | string | |
| `notifiable_type`, `notifiable_id` | string + big integer, indexed | The user in that system's `users` table |
| `data` | json | Title, text, link and the system that sent it |
| `read_at` | timestamp, nullable | |
| `created_at`, `updated_at` | timestamps | Extra index on `created_at`. Messages older than 30 days are deleted |

---

## 31 December: will the supplier replace a defect? (Inventory, Procurement)
Migrations: `database/migrations/inventory/2026_12_31_100000_add_will_replace_to_delivery_lines.php` and `database/migrations/procurement/2026_12_31_100000_add_will_replace_to_receipt_lines.php`

No new table. `delivery_lines` (Inventory) and `receipt_lines` (Procurement) each get one column:

| Column | Change | Notes |
|---|---|---|
| `will_replace` | **added**, boolean, default true | False: the supplier will not replace the defective units, so the order no longer waits for them. Defects recorded before count as true |

To add it on a computer that already has data: `php artisan autobattery:install` (without `--fresh`). Update Inventory and Procurement together.

---

## No new table, but new event types in `link_outbox`

These are rows of the existing `link_outbox` table. They need no schema change.

| Event | From → To | What it does |
|---|---|---|
| `po.ordered` | Procurement → Inventory | An order was placed, for the bell |
| `po.closed` | Procurement → Inventory | No longer sent |
| `delivery.received` | Inventory → Procurement | Good and defective units, so Procurement makes the GRN (`receipts`) |
| `receipt.posted` | Procurement → Accounting | Now also carries the defect value and lines, so Accounting makes the bill and shows the defective units on it |
| `proof.stored` | Sales / Accounting → HQ | A copy of a payment or receipt picture for HQ (the file is read when the event is sent, not stored in the table) |
| `notify` | between the four systems | A message for the other system's bell |

The old Procurement → Inventory `receipt.posted` event is no longer sent. Its receiver is kept only for events that may still be waiting in an outbox.
