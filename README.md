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

## Try it on your own computer

For the first try, each person runs **only their own system**. No database server and no connection to another laptop is needed. Connecting the laptops comes later.

### 1. Install what you need

- [Git](https://git-scm.com/downloads)
- [PHP](https://www.php.net/downloads) 8.2 or newer (on Windows, the PHP that comes with XAMPP or Laragon is fine if it is 8.2 or newer)
- [Composer](https://getcomposer.org/download/)

Open a new terminal (PowerShell on Windows) and check them:

```bash
git --version
php -v
composer -V
php -m
```

The last list must include `pdo_sqlite`, `intl` and `zip`. If one is missing, run `php --ini` to find your `php.ini`, remove the `;` in front of `extension=pdo_sqlite`, `extension=intl` or `extension=zip`, save, and open a new terminal.

### 2. Download the project

Run these one at a time:

```bash
git clone https://github.com/Fighter224/autobattery-v2.git
cd autobattery-v2
php -r "copy('.env.sqlite.example', '.env');"
composer install --ignore-platform-req=php+
php artisan key:generate
```

### 3. Choose your system

Open the file `.env` in a text editor, find these two lines, and change both to your system. Type the name in small letters.

| Your system | `AUTOBATTERY_SYSTEMS=` | `DB_CONNECTION=` |
|---|---|---|
| Procurement | `procurement` | `procurement` |
| Inventory | `inventory` | `inventory` |
| Sales | `sales` | `sales` |
| Accounting | `accounting` | `accounting` |

For example, for Sales:

```
AUTOBATTERY_SYSTEMS=sales
DB_CONNECTION=sales
```

Leave the other lines as they are. Save the file.

### 4. Load the data and start

```bash
php artisan autobattery:install --demo
php artisan serve
```

The first command creates your system's database and loads three months of made-up business. It also prints a few "not updated" lines, because the other systems aren't connected yet. **That is normal.**

Open http://127.0.0.1:8000. Only your system is listed. Press `Ctrl+C` in the terminal to stop.

### 5. Sign in

Use your system's own account. Every password is `autobattery123`.

| System | Use this now | For later, needs HQ |
|---|---|---|
| Procurement | `procurement@gmail.com` | `procurement.hq@gmail.com` |
| Inventory | `inventory@gmail.com` | `inventory.hq@gmail.com` |
| Sales | `sales@gmail.com` | `sales.hq@gmail.com` |
| Accounting | `accounting@gmail.com` | `accounting.hq@gmail.com` |

HQ itself uses `hq@gmail.com`. In any other system, that account needs HQ to be on, like everyone in HQ → Staff. HQ checks these accounts at every sign-in; people already signed in stay signed in when HQ goes off.

These are demo logins, the same in every copy. Change them before using the app for real or on a shared network.

### 6. Check that it works

| Do this | You should see |
|---|---|
| Sign in with your system's own account | Your dashboard, with figures and charts |
| Open the other pages in the menu | Your system's records |
| Open **Other systems (live)** | "Data can't be fetched". Normal: the others aren't connected yet |
| Sign out, then sign in with the `.hq` account | "HQ can't be reached". Normal: HQ isn't connected yet |

If you see all four, your computer is ready. Next: [Run it on five computers](#run-it-on-five-computers).

### Run all five on one computer

For the person who tests everything together. Skip step 3, so `.env` keeps all five systems, and do the rest. Then:

- Run `php artisan schedule:work` in a second terminal, to keep the systems in sync.
- Run `php artisan autobattery:check`. All five should say `OK`.
- To make systems look switched off, set `LINK_PRETEND_OFFLINE=hq,inventory` in `.env` and restart `php artisan serve`. Empty it again afterwards.

### If something goes wrong

| Problem | Fix |
|---|---|
| `php` or `composer` is not recognised | Install it or add its folder to PATH, then open a new terminal |
| `could not find driver` | Turn on `pdo_sqlite` in `php.ini` (step 1) |
| Composer says `ext-intl` or `ext-zip` is missing | Turn it on in `php.ini` (step 1) |
| `No application encryption key` | Run `php artisan key:generate` |
| Port 8000 is in use | Run `php artisan serve --port=8001` and open that port instead |
| The home page lists all five systems, or the wrong one | Check the two lines in `.env` (step 3), restart `php artisan serve`, and run `php artisan autobattery:install --demo` |
| "There is already data here" | Run `php artisan autobattery:install --fresh --demo` (this deletes all data and starts over) |
| A change in `.env` does nothing | Stop `php artisan serve` and start it again |

## Import the example data by hand

`php artisan autobattery:install --demo` loads the example data for you. To import it yourself instead, use these ready-made files. Each has the tables, the logins and three months of made-up business (September to December 2026):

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

Don't run `autobattery:install --demo` or `autobattery:demo` after importing: the data is already there.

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
            tables, read live
   every system ◀────────────────────▶ the systems that need them (Other systems (live))
```

- **Shared lists** (locations, staff, products, suppliers) are copied into each system's `link_references` table, or into `users` for staff logins. Staff use the same email and password in every system they are allowed into, and HQ checks it when they sign in.
- **Events** are saved in the sender's `link_outbox` table in the same transaction as the business change, then sent. If the other system is offline, the sale or delivery still goes through. The event waits and is sent by the next sync. Every event is safe to receive twice.
- **Sync** runs every minute (`php artisan schedule:work`, or a cron job running `php artisan schedule:run`). Each dashboard also has a **Sync now** button.

- **Live tables**: **Other systems (live)** in every menu reads another system's table at that moment, and saves nothing. If the other system doesn't answer, it shows "Data can't be fetched" with a **Try again** button. `app/Link/Tables.php` sets which tables and columns are shared, and which systems are offered them.

### Link requests

One route, `POST /link/{system}/{action}` (`routes/link.php`), with the header `Authorization: Bearer <LINK_TOKEN>` and a JSON body.

| Action | Answered by | Body | Returns |
|---|---|---|---|
| `ping` | every system | – | `ok` |
| `table` | every system | `name`, `search`, `page` | one page (25 rows) of a live table |
| `summary` | every system | `branch` (optional) | dashboard figures |
| `report` | every system | `name`, `branch` (optional) | one dashboard chart |
| `login` | HQ | `email`, `password` | the staff record, or nothing if refused |
| `feed.locations`, `feed.staff` | HQ | – | full list to copy |
| `feed.products` | Inventory | – | full list to copy |
| `feed.suppliers` | Procurement | – | full list to copy |
| `stock` | Inventory | `location_id` | units on hand per battery |
| `backup.store`, `backup.list`, `backup.get` | HQ | `system`, and `data` + `sha256` or `id` | save, list or fetch a system's backup |
| `backup.make` | every system except HQ | – | its whole database, compressed |
| `event` | Inventory, Accounting | `event_id`, `kind`, `payload` | `ok` |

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

## Backup and recovery

Every system has **Settings → Backup & recovery**, for admins (for example `sales@gmail.com`). The backups are kept at HQ.

- **Back up now** sends a copy of the system's database to HQ. One is also made every day while `php artisan schedule:work` is running.
- **Restore** fetches the chosen backup from HQ and replaces this system's data with it. The current data is saved on this computer first, as a "Before restore" copy, so a restore can be undone.
- **Download** saves one backup as a file, for example on a USB drive. **Upload a backup file** restores from such a file, and works without HQ. A file from another system or another version is refused.
- HQ's page also lists every backup file by date and time, with filters, and warns when a system has had no backup for 2 days. **Back up all systems** and **Download all** are there too. Keep a downloaded copy away from the HQ computer.

HQ keeps the last 7 backups of each system, and always the newest "All systems" one. When HQ is off, a backup is saved on the system's own computer only, and can be restored from there or from a downloaded file.

Restoring one system doesn't change the others, so they may no longer match. To keep all five in step, restore each one to the same "All systems" backup.

Backups are files in `storage/app/private/backups/<system>/` on HQ, so there is no extra database table. To put a downloaded zip back on a new HQ computer, extract it into `storage/app/private/backups/`. Backups contain customer details and password hashes, and any computer with the `LINK_TOKEN` can ask HQ for them.

Backups work with every database: SQLite, SQL Server, MySQL and PostgreSQL. Whatever the system uses, the backup file is the same kind (a compressed SQLite file of every table), so it can be checked, downloaded and restored the same way. A restore puts back the rows only: the database's tables must already be there, made by `autobattery:install` at the same version. On SQL Server, a backup waits for people saving at that moment unless the database allows snapshot reads (`ALTER DATABASE autobattery_procurement SET ALLOW_SNAPSHOT_ISOLATION ON`).

## Run it on five computers

1. Make sure every computer has the same version (`git pull`).
2. Put the same block in `.env` on **all five**, with each computer's own address (with ZeroTier, its ZT IP) and one shared token:

   ```
   HQ_URL=http://<HQ computer>:8000
   PROCUREMENT_URL=http://<Procurement computer>:8000
   INVENTORY_URL=http://<Inventory computer>:8000
   SALES_URL=http://<Sales computer>:8000
   ACCOUNTING_URL=http://<Accounting computer>:8000
   LINK_TOKEN=<the same long random text>
   ```

3. Check that `AUTOBATTERY_SYSTEMS` and `DB_CONNECTION` name the one system this computer runs (on the HQ computer, `hq`). Set its database settings (`SALES_DB_*`) if it doesn't use SQLite.
4. Run `php artisan autobattery:install --fresh --demo` on all five, so the records match. **This deletes the data in that computer's system.**
5. Run `php artisan serve --host=0.0.0.0`, and `php artisan schedule:work` in a second terminal. Allow port 8000 through the firewall on the ZeroTier network. On Linux, use `PHP_CLI_SERVER_WORKERS=4 php artisan serve --host=0.0.0.0 --no-reload`, so HQ can answer others while its own dashboard is loading.
6. Run `php artisan autobattery:check`. It tests the link to every system and says what is wrong.

### Our ZeroTier test

`.env.zerotier.example` already has the five addresses below, so nobody has to type them.

| System | Laptop | ZT IP | `AUTOBATTERY_SYSTEMS=` and `DB_CONNECTION=` |
|---|---|---|---|
| HQ | Idris | 10.171.223.129 | `hq` |
| Procurement | Huda | 10.171.223.171 | `procurement` |
| Inventory | Anieys | 10.171.223.113 | `inventory` |
| Sales | Wani | 10.171.223.77 | `sales` |
| Accounting | Fares | 10.171.223.193 | `accounting` |

On each laptop:

1. Get the latest version and copy the file:

   ```bash
   git pull
   php -r "copy('.env.zerotier.example', '.env');"
   php artisan key:generate
   ```

2. In `.env`, change the two `CHANGE_ME` lines to your system (table above), and set `LINK_TOKEN=` to the token Idris sends you. The token is never put on GitHub.
3. On Windows, make the ZeroTier network **Private** (Settings → Network & internet → the ZeroTier network), so the others can reach port 8000. Check with `ping 10.171.223.129`.
4. Install in this order: HQ first, then Inventory and Procurement, then Sales and Accounting.

   ```bash
   php artisan autobattery:install --fresh --demo
   ```

5. Start the app in one terminal and the sync in a second:

   ```bash
   php artisan serve --host=0.0.0.0
   php artisan schedule:work
   ```

6. When all five are running, run `php artisan autobattery:check`. Every line should say `OK`. A `timed out` line means that laptop's app isn't running, or its firewall blocks port 8000.

The link uses plain HTTP, and HQ sign-ins send the password through it. Use it only on a private, encrypted network such as ZeroTier, or put HTTPS in front.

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
| `php artisan test` | Tests every screen and the full buy → receive → sell → bill flow, live tables, both kinds of sign-in, backup and recovery, and a system being offline |
| `php artisan autobattery:install --demo` | Sets up this computer's systems with the ready-made example business |
| `php artisan autobattery:backup` | Backs up this computer's systems to HQ |
| `php artisan autobattery:check` | Tests the link to every system |
| `php artisan autobattery:move-from-sqlite` | After switching a system from SQLite to MySQL, PostgreSQL or SQL Server (and running `autobattery:install`), copies its data from the old SQLite file into the new database |
| `php artisan autobattery:install --fresh` | Deletes and recreates the databases of the systems on this computer |
| `php artisan autobattery:demo` | Fills empty systems with about three months of made-up business, made through the real actions |
| `php artisan autobattery:sync` | Sends waiting events and refreshes the shared lists |
| `php scripts/build-sql.php` | Rebuilds `database/sql/` from the migrations (no database server needed) |
| `php scripts/build-demo-sql.php` | Rebuilds `database/sql/*/demo/` from SQLite databases filled by `autobattery:demo` |
| `python3 scripts/build-erd.py` | Rebuilds the ERD from `database/sql/mysql/` |
| `python3 scripts/build-erd-clean.py` | Rebuilds the clean ERD (takes about a minute) |

Rerun the build scripts after changing a migration, so the SQL files and the ERD stay the same as the database.

Code layout: `app/Systems/<System>/` (models, business actions, screens), `app/Link/` (data link), `database/migrations/<system>/`, `database/starter/` (starting data).
