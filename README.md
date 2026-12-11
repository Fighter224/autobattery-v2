# AutoBattery

Five linked systems for a car battery business. Each system has its own database, and they share data through a data link.

| System | Database | Business tables | What it does |
|---|---|---|---|
| HQ | PostgreSQL | locations, users | Locations and staff logins for every system; live figures from all systems |
| Procurement | SQL Server | suppliers, purchase_orders, purchase_order_lines, receipts | Buying from suppliers and receiving goods |
| Inventory | MySQL | products, stock_balances, stock_movements, transfers, transfer_lines | Products, stock at every location, transfers |
| Sales | MySQL | customers, vehicles, invoices, invoice_items, payments, warranties | Selling batteries at the branches |
| Accounting | PostgreSQL | supplier_bills, supplier_payments, operating_expenses | Paying suppliers, running costs |

20 business tables in total. The ERD, with labelled relationships and business rules, is `docs/erd/AutoBattery-v2-ERD.drawio` (A1 landscape). A clean version without the rules is `docs/erd/AutoBattery-v2-ERD-Clean.drawio`. Open both with [draw.io](https://app.diagrams.net).

## Try it (quickest way)

Runs all five systems on one computer, with no database server to set up. You need:

- [Git](https://git-scm.com/downloads)
- [PHP](https://www.php.net/downloads) 8.2 or newer, with the `pdo_sqlite`, `intl` and `zip` extensions (check with `php -m`)
- [Composer](https://getcomposer.org/download/)

```bash
git clone https://github.com/Fighter224/autobattery-v2.git
cd autobattery-v2
php -r "copy('.env.sqlite.example', '.env');"
composer install --ignore-platform-req=php+
php artisan key:generate
php artisan autobattery:install
php artisan autobattery:demo
php artisan serve
```

`autobattery:demo` is optional: it fills the systems with three months of made-up business. The Composer option is needed on PHP 8.5 and does no harm on older versions.

Open http://127.0.0.1:8000 and sign in:

| System | Email | Password |
|---|---|---|
| HQ (also works in every other system) | `hq@gmail.com` | `autobattery123` |
| Procurement | `procurement@gmail.com` | `autobattery123` |
| Inventory | `inventory@gmail.com` | `autobattery123` |
| Sales | `sales@gmail.com` | `autobattery123` |
| Accounting | `accounting@gmail.com` | `autobattery123` |

These are demo logins, the same in every copy. Change them before using the app for real or on a shared network.

Keep the systems in sync by running `php artisan schedule:work` in a second terminal. To start over, run `php artisan autobattery:install --fresh` (this deletes all data).

## Import the example data by hand

`php artisan autobattery:demo` makes example data for you. To import it yourself instead, use these ready-made files. Each has the tables, the logins and three months of made-up business (September to December 2026):

| Database | Folder |
|---|---|
| MySQL / MariaDB (XAMPP, Laragon) | [`database/sql/mysql/demo`](database/sql/mysql/demo) |
| PostgreSQL | [`database/sql/postgresql/demo`](database/sql/postgresql/demo) |
| SQL Server | [`database/sql/sqlserver/demo`](database/sql/sqlserver/demo) |

Import **all five** files, each into its own empty database. Records in one system point to records in the others.

### All five on MySQL (XAMPP)

1. Download the project and its packages. The `pdo_mysql` PHP extension must be on.

   ```bash
   git clone https://github.com/Fighter224/autobattery-v2.git
   cd autobattery-v2
   php -r "copy('.env.mysql.example', '.env');"
   composer install --ignore-platform-req=php+
   php artisan key:generate
   ```

2. Start MySQL. In phpMyAdmin, open the **SQL** tab and create the databases:

   ```sql
   CREATE DATABASE autobattery_hq          CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE DATABASE autobattery_procurement CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE DATABASE autobattery_inventory   CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE DATABASE autobattery_sales       CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE DATABASE autobattery_accounting  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

3. Click each database, open **Import**, and choose the file with the same name: `hq.sql` into `autobattery_hq`, and so on. All the files are under 2 MB.

4. If your MySQL has a password, put it in the five `*_DB_PASSWORD=` lines of `.env`. Then run `php artisan serve` and open http://127.0.0.1:8000.

Don't run `autobattery:demo` after importing: the data is already there.

### PostgreSQL or SQL Server

Create the same five databases, then import each file into its own database, for example:

```bash
psql -U postgres -d autobattery_hq -f database/sql/postgresql/demo/hq.sql
sqlcmd -S localhost -U sa -d autobattery_procurement -I -f 65001 -i database/sql/sqlserver/demo/procurement.sql
```

Copy `.env.example` to `.env` and fill in the database settings. It expects PostgreSQL for HQ and Accounting, MySQL for Inventory and Sales, and SQL Server for Procurement.

## How the systems are linked

```
            locations, staff logins
   HQ ───────────────────────────────▶ Procurement, Inventory, Sales, Accounting
            products and prices
   Inventory ────────────────────────▶ Procurement, Sales
            suppliers
   Procurement ──────────────────────▶ Accounting
            goods received (event)
   Procurement ──────────────────────▶ Inventory (stock goes up), Accounting (bill to record)
            invoice issued / cancelled (event)
   Sales ────────────────────────────▶ Inventory (stock goes down / back up)
            live figures
   every system ─────────────────────▶ HQ dashboard
```

- **Shared lists** (locations, staff, products, suppliers) are copied into each system's `link_references` table, or into `users` for staff logins. Staff use the same email and password in every system they are allowed into.
- **Events** are saved in the sender's `link_outbox` table in the same transaction as the business change, then sent. If the other system is offline, the sale or delivery still goes through. The event waits and is sent by the next sync. Every event is safe to receive twice.
- **Sync** runs every minute (`php artisan schedule:work`, or a cron job running `php artisan schedule:run`). Each dashboard also has a **Sync now** button.

## Run it on the real database servers (Docker)

Needs Docker. One command starts PostgreSQL (HQ, Accounting), MySQL (Inventory, Sales), SQL Server (Procurement), the app, and the every-minute sync:

```bash
docker compose up -d --build
docker compose exec app php artisan autobattery:demo   # optional: three months of demo business (about 3 minutes)
```

Open http://localhost:8080. To look inside the databases with DBeaver, connect to `localhost` on port 5433 (PostgreSQL, user `autobattery`), 3307 (MySQL, user `root`) or 1434 (SQL Server, user `sa`). The demo passwords are in `compose.yaml`. `docker compose down` stops everything and keeps the data; `docker compose down -v` deletes the data too.

## Making a sale

In Sales, **New sale** (first in the menu, and a button on the dashboard) takes the cashier through three steps: customer (or walk-in) → batteries → payment. The battery list shows each battery's price and how many are in stock at the branch, asked live from Inventory. **Complete sale** records the invoice, takes the batteries out of stock, records the payment and works out the change. A fleet or workshop customer can pay later; their invoice stays open under Invoices until it is paid. If Inventory is offline, the sale still goes through, and the stock change is sent when the link is back.

## Dashboards

Every system opens on a dashboard with its headline figures, charts and a list of work waiting (late deliveries, low stock, unpaid invoices, bills coming due). HQ shows live figures and charts from all five systems, fetched through the data link, so it still works when the systems run on different computers. If a system is offline, its card and charts say so.

## Run it on five computers

On each computer, in `.env`:

1. `AUTOBATTERY_SYSTEMS=` the one system it runs, for example `sales`.
2. The address of every other system, for example `HQ_URL=http://192.168.1.10:8000`.
3. The same `LINK_TOKEN` as every other computer.
4. That system's database settings (`SALES_DB_*`), and `DB_CONNECTION=sales`.

Then run `php artisan autobattery:install` and `php artisan serve --host=0.0.0.0`.

To set up a database without the app, import its file from `database/sql/<mysql|postgresql|sqlserver>/<system>.sql` into an empty database.

## Staff roles

Each staff account belongs to one location (set in HQ → Staff). Cashiers work for their own branch only: New sale is fixed to their branch, and they see only their branch's invoices, payments and dashboard figures. Managers and admins work across all branches. Invoice numbers carry the branch code (for example INV-BKCBENUT-261210-001), so branches never share a counter.

| Role | Can sign in to |
|---|---|
| admin, manager | every system (managers approve transfers and expenses) |
| storekeeper | Procurement, Inventory |
| cashier | Sales |
| accountant | Accounting |

## For developers

| Command | What it does |
|---|---|
| `php artisan test` | Tests every screen and the full buy → receive → sell → bill flow, including a system being offline |
| `php artisan autobattery:install --fresh` | Deletes and recreates the databases of the systems on this computer |
| `php artisan autobattery:demo` | Fills empty systems with about three months of made-up business, made through the real actions |
| `php artisan autobattery:sync` | Sends waiting events and refreshes the shared lists |
| `php scripts/build-sql.php` | Rebuilds `database/sql/` from the migrations (no database server needed) |
| `php scripts/build-demo-sql.php` | Rebuilds `database/sql/*/demo/` from SQLite databases filled by `autobattery:demo` |
| `python3 scripts/build-erd.py` | Rebuilds the ERD from `database/sql/mysql/` |
| `python3 scripts/build-erd-clean.py` | Rebuilds the clean ERD (takes about a minute) |

Rerun the build scripts after changing a migration, so the SQL files and the ERD stay the same as the database.

Code layout: `app/Systems/<System>/` (models, business actions, screens), `app/Link/` (data link), `database/migrations/<system>/`, `database/starter/` (starting data).
