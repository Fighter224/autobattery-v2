# AutoBattery

Five linked systems for a car battery business. Each system has its own database, and they share data through a data link.

| System | Database | Business tables | What it does |
|---|---|---|---|
| HQ | PostgreSQL | locations, users, backup_schedules | Locations and staff logins for every system; live figures from all systems; when each system backs up |
| Procurement | SQL Server | suppliers, supplier_products, purchase_orders, purchase_order_lines, receipts | Buying from suppliers at their listed prices; goods received notes (GRN) |
| Inventory | MySQL | products, stock_balances, stock_movements, transfers, transfer_lines, deliveries, delivery_lines | Products, stock at every location, transfers, receiving deliveries |
| Sales | MySQL | customers, vehicles, invoices, invoice_items, payments, warranties | Selling batteries at the branches |
| Accounting | PostgreSQL | supplier_bills, supplier_payments, operating_expenses | Paying suppliers, running costs, profit & loss |

24 business tables in total (HQ 3, Procurement 5, Inventory 7, Sales 6, Accounting 3). Procurement, Inventory, Sales and Accounting also have a `notifications` table for the bell, so 28 tables with those. Every system also has the app's own tables (`link_outbox`, `sessions`, `cache` and so on), which are not counted here.

Each record is kept by one system only. The others read it from its owner through the API when they need it; they keep its ID, never a copy. Only HQ has a `users` table.

The ERD, with labelled relationships and business rules, is `docs/erd/AutoBattery-v2-ERD.drawio` (A1 landscape). A clean version without the rules is `docs/erd/AutoBattery-v2-ERD-Clean.drawio`. Open both with [draw.io](https://app.diagrams.net). **The ERD drawings have not been updated yet** for the tables added in December (supplier price list, deliveries, GRN lines, defect bills, payment pictures, notifications, backup schedule). Every table and column added or changed since then is listed in [CHANGELOG-TABLES.md](CHANGELOG-TABLES.md).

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

For pictures of payments (Sales and Accounting), two more things help. Both are optional:

- `gd` in the list makes big phone photos smaller before they are saved. Without it, pictures are kept as they are. To turn it on, remove the `;` in front of `extension=gd`.
- Phone photos are often 3 to 5 MB, but PHP accepts only 2 MB unless told. In `php.ini`, set `upload_max_filesize = 8M` and `post_max_size = 16M`. (The Docker setup already does both.)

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
php artisan autobattery:serve
```

The first command creates your system's database and loads three months of made-up business. It also prints a few "not updated" lines, because the other systems aren't connected yet. **That is normal.**

Open http://127.0.0.1:8000. Only your system is listed. Press `Ctrl+C` in the terminal to stop.

### 5. Sign in

Staff accounts exist only at HQ (HQ → Staff). The other systems have no `users` table: they ask HQ at every sign-in, so **HQ must be on to sign in**. Every password is `autobattery123`.

| System | Sign in with |
|---|---|
| HQ | `hq@gmail.com` |
| Procurement | `procurement@gmail.com` |
| Inventory | `inventory@gmail.com` |
| Sales | `sales@gmail.com` |
| Accounting | `accounting@gmail.com` |

These five are administrators, so each can open every system. Change their passwords at HQ before using the app for real or on a shared network.

People already signed in can go on working when HQ goes off. A person switched off at HQ is signed out everywhere within five minutes.

### 6. Check that it works

| Do this | You should see |
|---|---|
| Open your system's address | The sign-in page |
| Sign in while HQ is off or not connected yet | "HQ can't be reached". Normal: every sign-in is checked by HQ |
| Sign in when HQ is on | Your dashboard, with figures and charts |

If you see the first two, your computer is ready. Next: [Run it on five computers](#run-it-on-five-computers).

### Run all five on one computer

For the person who tests everything together. Skip step 3, so `.env` keeps all five systems, and do the rest. Then:

- Run `php artisan autobattery:check`. All five should say `OK`.
- To make systems look switched off, set `LINK_PRETEND_OFFLINE=hq,inventory` in `.env` and restart `php artisan serve`. Empty it again afterwards.

### If something goes wrong

| Problem | Fix |
|---|---|
| `php` or `composer` is not recognised | Install it or add its folder to PATH, then open a new terminal |
| `could not find driver` | Turn on `pdo_sqlite` in `php.ini` (step 1) |
| Composer says `ext-intl` or `ext-zip` is missing | Turn it on in `php.ini` (step 1) |
| `No application encryption key` | Run `php artisan key:generate` |
| Port 8000 is in use | Run `php artisan autobattery:serve --port=8001` and open that port instead |
| The home page lists all five systems, or the wrong one | Check the two lines in `.env` (step 3), restart `php artisan serve`, and run `php artisan autobattery:install --demo` |
| "There is already data here" | Run `php artisan autobattery:install --fresh --demo` (this deletes all data and starts over) |
| A change in `.env` does nothing | Stop `php artisan serve` and start it again |
| A payment picture won't upload | Set `upload_max_filesize = 8M` and `post_max_size = 16M` in `php.ini` (step 1), then restart `php artisan serve` |

## Import the example data by hand

`php artisan autobattery:install --demo` loads the example data for you. To import it yourself instead, use these ready-made files. Each has the tables and three months of made-up business (September to December 2026):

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
            locations, staff logins, backup schedule
   HQ ───────────────────────────────▶ Procurement, Inventory, Sales, Accounting
            products and prices
   Inventory ────────────────────────▶ Procurement, Sales
            suppliers
   Procurement ──────────────────────▶ Accounting
            orders to receive (read live); order placed (event po.ordered, for the bell)
   Procurement ──────────────────────▶ Inventory (delivery to expect)
            delivery received, good and defective (event delivery.received)
   Inventory ────────────────────────▶ Procurement (GRN made)
            GRN posted (event receipt.posted)
   Procurement ──────────────────────▶ Accounting (bill for the good units)
            invoice issued / cancelled (event)
   Sales ────────────────────────────▶ Inventory (stock goes down / back up)
            costs of batteries changed (event costs.changed)
   Procurement ──────────────────────▶ Inventory (message to its managers)
            pictures of payments (event proof.stored)
   Sales, Accounting ────────────────▶ HQ (a copy of each)
            messages for the bell (event notify)
   Procurement, Inventory, Sales, Accounting ◀──▶ each other
            sales and cost of sales figures, sales invoices (read live)
   Sales, Inventory ─────────────────▶ Accounting (Reports)
            live figures
   every system ─────────────────────▶ HQ dashboard
            tables, read live
   every system ◀────────────────────▶ the systems that need them (Other systems (live))
```

- **Shared lists** (locations, staff, products, suppliers, the backup schedule) are read from the system that owns them each time a page needs them, and never saved. A change at the owner shows straight away. When the owner is off, its names show as "Procurement is offline" (or "HQ is offline"); your own records, amounts and buttons still work. Things that need the owner's list, such as choosing a product for a new sale, wait until it is back.
- **Sign-in**: staff use the same email and password in every system they are allowed into. HQ checks it and never sends the password. Records keep the person's HQ number (`created_by`, `recorded_by` and so on).
- **Events** are saved in the sender's `link_outbox` table in the same transaction as the business change, then sent. If the other system is offline, the sale or delivery still goes through. The event waits and is sent by the next sync. Every event is safe to receive twice.
- **Sync** runs every minute (`php artisan schedule:work`, or a cron job running `php artisan schedule:run`). Each dashboard also has a **Check again** button, which shows which systems are online and sends what is waiting.

- **Deliveries**: Inventory reads the open purchase orders from Procurement and counts the goods in (good and defective), Procurement makes the GRN, and Accounting gets the bill. Inventory needs Procurement to be on to receive. After that each step is an event, so it waits if the next system is off. What is still to come is always worked out from Inventory's own count, so the same goods can't be received twice while a message waits. See [Deliveries and defects](#deliveries-and-defects).
- **Pictures** of payments stay on the computer where they were taken, and a copy is sent to HQ. See [Pictures of payments](#pictures-of-payments).
- **Notifications** between systems are events too (`notify`), so a message waits while the other system is off. HQ has no bell. See [Notifications](#notifications).
- **Live tables**: **Other systems (live)** in every menu reads another system's table at that moment, and saves nothing. If the other system doesn't answer, it shows "Data can't be fetched" with a **Try again** button. `app/Link/Tables.php` sets which tables and columns are shared, and which systems are offered them.

### Link requests

One route, `POST /link/{system}/{action}` (`routes/link.php`), with the header `Authorization: Bearer <LINK_TOKEN>` and a JSON body.

| Action | Answered by | Body | Returns |
|---|---|---|---|
| `ping` | every system | – | `ok` |
| `table` | every system | `name`, `search`, `page`, `filters` (optional) | one page (25 rows) of a live table |
| `summary` | every system | `branch` (optional) | dashboard figures |
| `report` | every system | `name`, `branch` (optional) | one dashboard chart |
| `figures` | Sales, Inventory | `name`, `from`, `to`, `branch` (optional) | money figures for a period (sales, cost of sales, invoice totals), for Accounting's reports |
| `login` | HQ | `email`, `password` | the staff record without the password, or nothing if refused |
| `staff` | HQ | `id` | one staff record, to check that someone signed in is still allowed |
| `feed.locations`, `feed.staff`, `feed.backup_schedule` | HQ | – | the full list |
| `feed.products` | Inventory | – | the full list |
| `feed.suppliers` | Procurement | – | the full list |
| `feed.orders` | Procurement | – | purchase orders for Inventory to receive: every open one, and the newest 500 that ended |
| `feed.receipts` | Procurement | `ids` | the goods received notes behind supplier bills |
| `feed.deliveries` | Inventory | `ids` | what was counted in those deliveries (same ids) |
| `feed.defects` | Inventory | – | every defective battery found, for Procurement's Defects page |
| `feed.costs` | Procurement | – | what each battery costs now (its highest current supplier cost), for Inventory |
| `stock` | Inventory | `location_id` | units on hand per battery |
| `backup.store`, `backup.list`, `backup.get` | HQ | `system`, and `data` + `sha256` or `id` | save, list or fetch a system's backup |
| `backup.make` | every system except HQ | – | its whole database, compressed |
| `proof.get` | Sales, Accounting, HQ | `path` | one picture of a payment (HQ answers from its copies) |
| `event` | every system | `event_id`, `kind`, `payload` | `ok` |

## Run it on the real database servers (Docker)

Needs Docker. One command starts PostgreSQL (HQ, Accounting), MySQL (Inventory, Sales), SQL Server (Procurement), the app, and the every-minute sync:

```bash
docker compose up -d --build
docker compose exec app php artisan autobattery:demo   # optional: three months of demo business (about 3 minutes)
```

Open http://localhost:8080. To look inside the databases with DBeaver, connect to `localhost` on port 5433 (PostgreSQL, user `autobattery`), 3307 (MySQL, user `root`) or 1434 (SQL Server, user `sa`). The demo passwords are in `compose.yaml`. `docker compose down` stops everything and keeps the data; `docker compose down -v` deletes the data too.

## Making a sale

In Sales, **New sale** (first in the menu, and a button on the dashboard) takes the cashier through three steps: customer (or walk-in) → batteries → payment. The battery list shows each battery's price and how many are in stock at the branch, asked live from Inventory. A battery with none in stock is listed but can't be chosen, and a sale can't be for more than the branch has; issuing a draft invoice checks the same. **Complete sale** records the invoice, takes the batteries out of stock, records the payment and works out the change, then opens the invoice, ready to print. Under each battery the invoice shows its warranty: the plan, its terms and the date it is valid until. Invoices, purchase orders and supplier bills print in black on white. A fleet or workshop customer can pay later; their invoice stays open under Invoices until it is paid. Sales takes no part payments: an invoice is always paid in full. The same goes for supplier bills in Accounting. If Inventory is offline, the sale still goes through, and the stock change is sent when the link is back.

## Deliveries and defects

1. **Procurement** makes a purchase order. It is always delivered to the central warehouse; branches get their stock by transfer. The products and their costs come from the supplier's price list (see below). The form asks what happens next: **Save as draft** (can still be edited, Inventory is not told) or **Order now**, which tells Inventory automatically. A draft is ordered later with **Mark as ordered**.
2. **Inventory → Deliveries to receive** lists what is coming to the warehouse. When the lorry arrives, **Receive** fills in the document number (from the order number; change it if the supplier's paper has its own, as the supplier bill gets the same number). For each battery, type how many arrived and how many are defective (with a reason); the good units are worked out. It can't be submitted until the numbers are right. Only the good ones go into stock. A delivery can come in parts.
3. **Procurement → Receipts** gets the goods received note (GRN) by itself, with the good and defective units and who received them. If Inventory chose **Supplier will replace**, defective units are still owed and the order stays "partly received" until the replacement comes (received on the same order, with its own GRN and bill), or until Procurement uses **Close (rest will not come)**. With **No replacement** they are no longer waited for. **Procurement → Defects** lists every defective battery with its supplier, reason and status (waiting, replaced, no replacement); the status changes by itself.
4. **Accounting → Supplier bills** gets one bill by itself, for the good units, to pay by the supplier's payment terms. Defective units are not charged: opening the bill shows them with their reason, and Procurement follows the replacement. When the replacement arrives it gets its own bill. A delivery with only defective units has no bill. There is no "New supplier bill" button: every bill comes from a delivery. A bill opens like a paper bill, with a Print button.

Each step tells the next system through the bell.

## Supplier price list

In Procurement, **Suppliers → Products & prices** lists the batteries a supplier sells and what each costs. A purchase order offers only that supplier's batteries, and takes the cost from the list. Changing a price later doesn't change orders already made. A warning is shown (but it can still be saved) when a cost is zero or not below the selling price. Only managers and admins can add products or change costs; storekeepers can see the list and make purchase orders from it.

**Battery costs** shows the same prices the other way round: every battery, with each supplier's cost under it, cheapest first. Batteries no supplier has a cost for are under **Needs cost**.

## New batteries and selling prices

1. **Inventory → Products → New product** adds the battery, without a price. Procurement gets a message to add its cost.
2. **Procurement → Battery costs** (the message's Open button goes straight to the battery) sets what a supplier charges. A battery can have several suppliers, each with its own cost. The battery can be ordered from then on. Inventory reads the cost straight away, and its managers get the message within about two minutes.
3. **Inventory's managers** get a message with the cost and a suggested price (cost + 30%, rounded up; `MARKUP_PERCENT` in `.env`). **Set price** shows the cost, the suggestion and the profit. Storekeepers can't set prices.
4. **Sales** can sell the battery once it has a price. Products without one are under the **Needs price** tab.

When a cost changes later, managers get a message to check the price; the price itself never changes on its own. With more than one supplier, the highest current cost is used.

## Profit & loss and Sales invoices

Accounting has **Reports → Profit & loss**: sales (from Sales), cost of the batteries sold (from Inventory), and running costs (Accounting's own), for any dates and any branch. The figures are asked live through the data link and nothing is saved. If Sales or Inventory doesn't answer, the page says which, and shows no net profit rather than a wrong one. Supplier bills are left out on purpose: stock counts as a cost when it is sold, not when it is bought.

**Reports → Sales invoices** reads the invoices from Sales live, with a tab for each status (issued invoices are the ones customers still owe), totals for each status, and a search.

## Pictures of payments

For e-wallet and bank transfer payments, Sales asks for a picture (a screenshot or a photo of the receipt) instead of typing a reference number. The reference number is still there, but optional. For card payments, a picture of the slip is optional; cash needs none. Accounting can add a picture to supplier payments and running costs.

**View picture** opens it. Pictures are saved on the system's own computer, under `storage/app/private/proofs/`, and a copy is sent to HQ. If the computer's files are lost, a restore from **Backup & recovery** brings the pictures back from HQ. JPG, PNG and WebP up to 5 MB are accepted; with PHP's `gd` they are made smaller (at most 1600 px), which also removes the photo's location data.

## Finding records in a list

Each list has tabs at the top for its main choice (status, type, brand, payment method), with how many records each has. Longer choices, such as location, supplier or customer, are dropdowns above the list, and the numbers on the tabs follow them.

## Notifications

Procurement, Inventory, Sales and Accounting have a bell at the top. It shows:

- the steps of a delivery (order coming, delivery received, bills made),
- a running cost waiting for a manager,
- low stock at a location, supplier bills due within 3 days, and invoices unpaid for 30 days (checked every hour, at most once a day each),
- messages from staff: **Send to another system** on a purchase order, stock balance, invoice or supplier bill writes a short message to another system, with a link to that record. The automatic messages need no such step.

Most messages have an **Open** button that goes to the record, in the same system or in another one (using the addresses in `.env`). Messages for another system wait in the outbox while it is off. Messages older than 30 days are deleted. HQ has no bell.

## Dashboards

Every system opens on a dashboard with its headline figures, charts and a list of work waiting (late deliveries, low stock, unpaid invoices, bills coming due). HQ shows live figures and charts from all five systems, fetched through the data link, so it still works when the systems run on different computers. If a system is offline, its card and charts say so.

## Triggers, stored procedures and reports

Each system's database has its own triggers and one stored procedure, shown on **Reports** in its menu. The list, with every JOIN and what it gives, is in [docs/DATABASE-PROGRAMS.md](docs/DATABASE-PROGRAMS.md). `php artisan autobattery:install` makes them. MySQL with its binary log on needs `log_bin_trust_function_creators=1` when the system's user is not a server admin.

Set `APP_DEBUG=false` in `.env`, so people see a clear error page instead of technical details.

## Backup and recovery

Every system has **Settings → Backup & recovery**, for admins (for example `sales@gmail.com`). The backups are kept at HQ.

- **Back up now** sends a copy of the system's database to HQ. Backups are also made at the times set at HQ (see [Backup schedule](#backup-schedule)) while `php artisan schedule:work` is running.
- **Restore** fetches the chosen backup from HQ and replaces this system's data with it. The current data is saved on this computer first, as a "Before restore" copy, so a restore can be undone.
- **Download** saves one backup as a file, for example on a USB drive. **Upload a backup file** restores from such a file, and works without HQ. A file from another system or another version is refused.
- HQ's page also lists every backup file by date and time, with filters, and warns when a system has had no backup for 2 days. **Back up all systems** and **Download all** are there too. Keep a downloaded copy away from the HQ computer.

HQ deletes a system's backups after the number of days set in the schedule (7 at first), but always keeps its newest one, and the newest "All systems" one. When HQ is off, a backup is saved on the system's own computer only, and can be restored from there or from a downloaded file.

Restoring one system doesn't change the others, so they may no longer match. To keep all five in step, restore each one to the same "All systems" backup.

Backups are files in `storage/app/private/backups/<system>/` on HQ; only the schedule is kept in a table (`backup_schedules`). To put a downloaded zip back on a new HQ computer, extract it into `storage/app/private/backups/`. Backups contain customer details and password hashes, and any computer with the `LINK_TOKEN` can ask HQ for them.

Backups work with every database: SQLite, SQL Server, MySQL and PostgreSQL. Whatever the system uses, the backup file is the same kind (a compressed, encrypted SQLite file of every table), so it can be checked, downloaded and restored the same way. The backup must be from the same version of AutoBattery. On SQL Server, a backup waits for people saving at that moment unless the database allows snapshot reads (`ALTER DATABASE autobattery_procurement SET ALLOW_SNAPSHOT_ISOLATION ON`).

### When tables or the whole database are lost

**Restore** makes missing tables again (with their triggers), then puts the data back. When the pages can't open any more, for example because the whole database is gone, run this on the system's own computer:

```bash
php artisan autobattery:recover          # or for one system: autobattery:recover sales
```

It makes the database, every table, the triggers and the stored procedure again, then loads the newest backup it can use, from HQ or from this computer. It asks before it changes anything, and does nothing when nothing is missing. In Docker: `docker compose exec app php artisan autobattery:recover`.

- Everything entered after that backup is lost.
- Keep `.env` somewhere safe: backups are encrypted with its `BACKUP_KEY` (or `LINK_TOKEN`).
- Another file: `autobattery:recover sales --file=<downloaded backup>`.
- `autobattery:install` (also a restart of the Docker container) makes a lost database again **empty**. Then use `autobattery:recover sales --force`, or **Restore** and choose the backup.
- On SQL Server, MySQL and PostgreSQL, making a database needs the server's admin in `.env` (`SQLSRV_ADMIN`, `MYSQL_ADMIN` or `PGSQL_ADMIN`, each with `_PASSWORD`), unless the system's own user may create databases. Docker already has them.
- While tables are missing no new backups are made, so a half-empty one never replaces a good one.

### Backup schedule

On HQ's **Backup & recovery** page, **Change schedule** sets:

- **Backups a day**: 1 to 4, and the time of each (for example 09:00 and 17:00).
- **Keep backups for**: how many days HQ keeps the files (1 to 90).
- **Own times for** a system, if one should back up at other times. The others follow the default.

The schedule is shared with every system through the link. A computer that was off at a backup time backs up as soon as it is on again. Each system's card shows its last and next backup, and **Missed** when a backup time passed without one. The check runs every minute with `php artisan schedule:work`.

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
5. Run `php artisan autobattery:serve`. It starts the pages (port 8000), the answers to the other systems (port 8010) and the every-minute sync, in one terminal. Allow both ports through the firewall on the ZeroTier network. Don't use plain `php artisan serve` for this: on Windows it handles one request at a time, so two systems asking each other at the same moment would both wait until they give up.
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
3. On Windows, make the ZeroTier network **Private** (Settings → Network & internet → the ZeroTier network), so the others can reach ports 8000 and 8010. Check with `ping 10.171.223.129`.
4. Install in this order: HQ first, then Inventory and Procurement, then Sales and Accounting.

   ```bash
   php artisan autobattery:install --fresh --demo
   ```

5. Start the app. One command runs the pages, the answers to the other systems and the sync:

   ```bash
   php artisan autobattery:serve
   ```

   Keep HQ's laptop on: without it nobody can sign in anywhere.

6. When all five are running, run `php artisan autobattery:check`. Every line should say `OK`. A `timed out` line means that laptop's app isn't running, or its firewall blocks ports 8000 and 8010.

### Updating to the version without copied tables

Until December 2026 every system kept its own copy of `users`, and of the shared lists in `link_references`. Inventory also kept a copy of Procurement's orders (`incoming_orders`, `incoming_order_lines`), and Procurement a copy of Inventory's counts (`receipt_lines`). The update removes them. No other data is lost.

1. HQ first: `git pull`, then `php artisan autobattery:install`. Leave HQ running.
2. Inventory second, with HQ on. Leave it running too.
3. Then Procurement, Sales and Accounting: `git pull`, then `php artisan autobattery:install`. (Procurement checks that Inventory has every received line before it removes its own copy.)

**Never use `--fresh` for this: it deletes your data.** Start each laptop with `php artisan autobattery:serve`.

The update saves a backup on the laptop, then changes who did what (orders, payments and so on) to the person's HQ number, matched by email. If HQ is off, or someone in the old table has no account at HQ, it stops and changes nothing. Afterwards sign in with an HQ account; passwords changed in the old tables no longer count. A laptop where `users` was already deleted by hand can be updated the same way. Backups made before the update can't be restored into the new version.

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
| `php artisan autobattery:serve` | Runs the pages, the answers to the other systems and the sync, in one terminal |
| `php artisan test` | Tests every screen and the full buy → receive (good and defective) → sell → bill flow, price lists, profit & loss, payment pictures, notifications, live tables, sign-in through HQ, backup and recovery with the schedule, and a system being offline |
| `php artisan autobattery:install --demo` | Sets up this computer's systems with the ready-made example business |
| `php artisan autobattery:backup` | Backs up this computer's systems to HQ |
| `php artisan autobattery:check` | Tests the link to every system |
| `php artisan autobattery:move-from-sqlite` | After switching a system from SQLite to MySQL, PostgreSQL or SQL Server (and running `autobattery:install`), copies its data from the old SQLite file into the new database |
| `php artisan autobattery:install --fresh` | Deletes and recreates the databases of the systems on this computer |
| `php artisan autobattery:demo` | Fills empty systems with about three months of made-up business, made through the real actions |
| `php artisan autobattery:sync` | Sends waiting events |
| `php artisan autobattery:notify-daily` | Makes today's low stock, bills due and unpaid invoice messages (runs every hour by itself) |
| `php scripts/build-sql.php` | Rebuilds `database/sql/` from the migrations (no database server needed) |
| `php scripts/build-demo-sql.php` | Rebuilds `database/sql/*/demo/` from SQLite databases filled by `autobattery:demo` |
| `python3 scripts/build-erd.py` | Rebuilds the ERD from `database/sql/mysql/` |
| `python3 scripts/build-erd-clean.py` | Rebuilds the clean ERD (takes about a minute) |

Rerun the build scripts after changing a migration, so the SQL files stay the same as the database. (The ERD drawings were not rebuilt for the December tables: see [CHANGELOG-TABLES.md](CHANGELOG-TABLES.md).)

Code layout: `app/Systems/<System>/` (models, business actions, screens), `app/Link/` (data link), `database/migrations/<system>/`, `database/starter/` (starting data).
