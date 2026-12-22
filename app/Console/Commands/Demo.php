<?php

namespace App\Console\Commands;

use App\Link\Refs;
use App\Link\Sync;
use App\Models\Logins\HqUser;
use App\Support\Notices;
use App\Support\Numbers;
use App\Support\Systems;
use App\Systems\Accounting\Actions\Bills;
use App\Systems\Accounting\Models\OperatingExpense;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Hq\Models\Location;
use App\Systems\Inventory\Actions\Deliveries;
use App\Systems\Inventory\Actions\Transfers;
use App\Systems\Inventory\Models\IncomingOrder;
use App\Systems\Inventory\Models\Product;
use App\Systems\Inventory\Models\StockBalance;
use App\Systems\Inventory\Models\Transfer;
use App\Systems\Procurement\Actions\PurchaseOrders;
use App\Systems\Procurement\Actions\SupplierPrices;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\Supplier;
use App\Systems\Sales\Actions\Invoices;
use App\Systems\Sales\Models\Customer;
use App\Systems\Sales\Models\Invoice;
use App\Systems\Sales\Models\Vehicle;
use App\Systems\Sales\Models\Warranty;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fills all five systems with a few months of made-up business, for demos and the dashboards.
 *
 * Every step goes through the same business actions as the screens, one day at a time, so the data link really runs:
 * orders reach Inventory, deliveries received there reach Procurement and Accounting, sales take stock out of the branch, and so on.
 * The names of people, companies and vehicles are invented.
 */
class Demo extends Command
{
    protected $signature = 'autobattery:demo {--days=90 : How many days of history to make} {--branches=6 : How many branches trade}';

    protected $description = 'Fill every system with demo business (all five systems must run on this computer)';

    private const SUPPLIERS = [
        ['Southern Battery Distributors Sdn Bhd', 'Amaron', 30, 4, 'Mr Lim Wei Jie', '07-331 2201'],
        ['Johor Power Parts Sdn Bhd', 'Century', 45, 3, 'Pn Noraini Ismail', '07-224 8810'],
        ['Euro Auto Electrics Sdn Bhd', 'Varta', 60, 7, 'Mr Kumar Selvam', '03-7781 4402'],
    ];

    /** Warranty plan used for each brand, by battery brand on the plan. */
    private const WARRANTY_BRAND = ['Amaron' => 'Amaron', 'Century' => 'Tuflong', 'Varta' => 'Varta'];

    private const FIRST = ['Ahmad', 'Siti', 'Muhammad', 'Nurul', 'Tan', 'Lee', 'Wong', 'Raj', 'Priya', 'Hafiz', 'Aisyah', 'Daniel', 'Mei Ling', 'Arif', 'Farah', 'Kumar', 'Chong', 'Zul', 'Lina', 'Hakim'];

    private const LAST = ['Abdullah', 'Rahman', 'Ismail', 'Hassan', 'Chee Keong', 'Kah Wai', 'Subramaniam', 'Yusof', 'Hamid', 'Mohd Noor', 'Jia Hui', 'Rajan', 'Osman', 'Aziz', 'Ling'];

    private const CARS = [['Perodua', 'Myvi'], ['Perodua', 'Axia'], ['Perodua', 'Bezza'], ['Proton', 'Saga'], ['Proton', 'X50'], ['Proton', 'Persona'],
        ['Honda', 'City'], ['Honda', 'Civic'], ['Toyota', 'Vios'], ['Toyota', 'Hilux'], ['Nissan', 'Almera'], ['Mitsubishi', 'Triton']];

    private Location $warehouse;

    /** @var Collection<int, Location> */
    private Collection $branches;

    /** @var Collection<int, Product> the batteries the business stocks */
    private Collection $range;

    private array $staff = [];

    private int $adminId;

    private Carbon $realNow;

    public function handle(): int
    {
        if (count(Systems::running()) < 5) {
            $this->error('Run this where all five systems run (AUTOBATTERY_SYSTEMS empty or all five).');

            return self::FAILURE;
        }
        if (Invoice::exists() || PurchaseOrder::exists()) {
            $this->error('There is already business in the systems. Start from empty: php artisan autobattery:install --fresh');

            return self::FAILURE;
        }

        mt_srand(2026);
        $this->realNow = now();
        $days = max(14, (int) $this->option('days'));
        $start = today()->subDays($days);
        Carbon::setTestNow($start->copy()->setTime(8, 0));

        $this->setUp((int) $this->option('branches'));
        $bar = $this->output->createProgressBar($days + 1);
        for ($d = 0; $d <= $days; $d++) {
            $day = $start->copy()->addDays($d);
            // No bell messages for the history: three months of them would bury today's (autobattery:notify-daily makes those).
            Notices::quietly(fn () => $this->day($day, $d, $days));
            $bar->advance();
        }
        $bar->finish();
        $this->newLine();

        Carbon::setTestNow();
        foreach (['procurement', 'inventory', 'sales', 'accounting'] as $system) {
            Notices::quietly(fn () => Sync::run($system));
        }
        $this->table(['What', 'How many'], [
            ['Purchase orders', PurchaseOrder::count()], ['Deliveries (goods received)', DB::connection('procurement')->table('receipts')->count()],
            ['Transfers', Transfer::count()], ['Stock movements', DB::connection('inventory')->table('stock_movements')->count()],
            ['Customers', Customer::count()], ['Invoices', Invoice::count()], ['Payments', DB::connection('sales')->table('payments')->count()],
            ['Supplier bills', SupplierBill::count()], ['Running costs', OperatingExpense::count()],
        ]);
        $this->components->info('Demo business is ready. Staff logins use the password autobattery123.');

        return self::SUCCESS;
    }

    private function setUp(int $branchCount): void
    {
        $this->warehouse = Location::where('location_type', 'warehouse')->firstOrFail();
        $this->branches = Location::where('location_type', 'branch')->where('active', true)->orderBy('code')->limit(max(1, $branchCount))->get();
        $this->adminId = (int) HqUser::where('email', 'hq@gmail.com')->value('id');

        // HQ: staff for each system, each at a location.
        $people = [['Aina Zulkifli', 'manager', $this->warehouse->id], ['Faizal Omar', 'storekeeper', $this->warehouse->id],
            ['Grace Tan', 'accountant', Location::where('location_type', 'headquarters')->value('id')]];
        foreach ($this->branches as $i => $branch) {
            $people[] = [self::FIRST[($i * 3) % 20].' '.self::LAST[($i * 7) % 15], 'cashier', $branch->id];
        }
        foreach ($people as [$name, $role, $location]) {
            $email = strtolower(str_replace(' ', '.', $name)).'@autobattery.test';
            $this->staff[$role][] = HqUser::create(['name' => $name, 'email' => $email, 'password' => 'autobattery123', 'role' => $role, 'location_id' => $location])->name;
        }

        // Inventory: selling prices by battery size, and the range the business stocks (a third of the catalogue).
        foreach (Product::all() as $product) {
            $product->update(['selling_price' => $this->price($product)]);
        }
        $this->range = Product::orderBy('sku')->get()->groupBy('brand')->flatMap(fn ($rows) => $rows->values()->filter(fn ($p, $i) => $i % 3 === 0))->values();

        // Procurement: one supplier per brand.
        foreach (self::SUPPLIERS as [$name, $brand, $terms, $lead, $contact, $phone]) {
            Supplier::create(['name' => $name, 'contact' => $contact, 'phone' => $phone, 'email' => 'orders@'.strtolower(strtok($name, ' ')).'.test',
                'payment_terms_days' => $terms, 'lead_time_days' => $lead]);
        }

        // Sales: regular customers with their cars.
        for ($i = 0; $i < 45; $i++) {
            $customer = Customer::create(['name' => self::FIRST[$i % 20].' '.self::LAST[($i * 4 + 3) % 15],
                'phone' => '01'.mt_rand(0, 9).'-'.mt_rand(200, 999).' '.mt_rand(1000, 9999)]);
            [$brand, $model] = self::CARS[$i % count(self::CARS)];
            Vehicle::create(['customer_id' => $customer->id, 'plate_number' => $this->plate(), 'car_brand' => $brand, 'car_model' => $model, 'year' => mt_rand(2012, 2025)]);
        }
        Customer::create(['name' => 'Walk-in customer', 'notes' => 'For counter sales without customer details.']);

        foreach (['procurement', 'inventory', 'sales', 'accounting'] as $system) {
            Sync::run($system);
        }
        Refs::forget();

        // Procurement: each supplier's price list, every battery of its brand at 68% of the selling price.
        foreach (Supplier::all() as $supplier) {
            $brand = collect(self::SUPPLIERS)->firstWhere(0, $supplier->name)[1];
            foreach (Product::where('brand', $brand)->orderBy('sku')->get() as $product) {
                SupplierPrices::set($supplier, $product->id, round((float) $product->selling_price * 0.68, 2));
            }
        }
    }

    private function day(Carbon $day, int $d, int $days): void
    {
        // Nothing happens later than the real time now (today's business so far).
        $at = fn (int $hour, int $minute = 0) => Carbon::setTestNow($day->copy()->setTime($hour, $minute)->min($this->realNow->copy()->subMinutes(mt_rand(1, 40))));

        // Monday: order from every supplier for the warehouse; the opening order is bigger.
        if ($d === 0 || $day->isMonday()) {
            $at(9);
            foreach (Supplier::all() as $supplier) {
                $this->order($supplier, $d === 0 ? 3 : 1);
            }
        }

        // Deliveries arrive at the warehouse after the supplier's lead time and are received in Inventory.
        // Bills reach Accounting by themselves; it pays them near their due date.
        $at(10);
        $this->receiveDeliveries($day, $d, $days);
        $at(11);
        $this->payBills($day, $d, $days);

        // Tuesday and Friday: top up the branches from the warehouse.
        if ($day->isTuesday() || $day->isFriday() || $d === 4) {
            $at(8, 30);
            foreach ($this->branches as $branch) {
                $this->restock($branch);
            }
        }

        // Every branch sells batteries.
        foreach ($this->branches as $b => $branch) {
            $count = $day->isSunday() ? mt_rand(0, 1) : mt_rand(1, 4) + ($b === 0 ? 1 : 0);
            for ($n = 0; $n < $count; $n++) {
                $at(mt_rand(9, 18), mt_rand(0, 59));
                $this->sell($branch, $d, $days);
            }
        }

        // Running costs: rent and utilities on the 1st, salaries on the 25th, small costs now and then.
        $at(17);
        $this->expenses($day, $d, $days);
    }

    private function order(Supplier $supplier, int $weeks): void
    {
        $brand = collect(self::SUPPLIERS)->firstWhere(0, $supplier->name)[1];
        // Order what the warehouse is running low on (everything, for the opening order).
        $products = $this->range->where('brand', $brand)->filter(fn ($p) => $weeks > 1
            || (int) StockBalance::where(['location_ref' => $this->warehouse->id, 'product_id' => $p->id])->value('on_hand') < 12);
        if ($products->isEmpty()) {
            return;
        }
        $po = PurchaseOrder::create(['po_number' => Numbers::next(PurchaseOrder::class, 'po_number', 'PO'), 'supplier_id' => $supplier->id,
            'location_ref' => $this->warehouse->id, 'status' => 'draft', 'expected_at' => today()->addDays($supplier->lead_time_days), 'created_by' => $this->adminId]);
        // Each line is priced from the supplier's price list.
        $prices = $supplier->products()->where('active', true)->pluck('unit_cost', 'product_ref');
        foreach ($products as $product) {
            $po->lines()->create(['product_ref' => $product->id, 'ordered_qty' => mt_rand(3, 6) * 2 * $weeks, 'unit_cost' => $prices[$product->id]]);
        }
        PurchaseOrders::markOrdered($po);
    }

    /**
     * The warehouse storekeeper receives what arrived: some deliveries come in two parts, about 1 in 8 has a defective
     * battery or two (sent back, the supplier still owes them), and the replacements come a few days later.
     * Now and then the supplier cannot send the rest and Procurement closes the order short.
     */
    private function receiveDeliveries(Carbon $day, int $d, int $days): void
    {
        $lead = collect(self::SUPPLIERS)->pluck(3, 0);
        foreach (IncomingOrder::with('lines', 'deliveries')->where('status', 'open')->orderBy('po_number')->get() as $order) {
            $last = $order->deliveries->max('received_at');
            $due = $last ? $last->copy()->addDays(mt_rand(2, 5)) : $order->ordered_at->copy()->addDays((int) ($lead[$order->supplier_name] ?? 5));
            if ($due->startOfDay()->gt($day) || ($days - $d < 3 && mt_rand(0, 1))) {
                continue;
            }
            if ($last && mt_rand(1, 6) === 1) {
                PurchaseOrders::close(PurchaseOrder::findOrFail($order->id), 'Supplier cannot send the rest');

                continue;
            }

            $partial = ! $last && mt_rand(1, 5) === 1;
            $lines = $order->lines->filter(fn ($l) => $l->outstanding() > 0)
                ->mapWithKeys(fn ($l) => [$l->id => ['good' => $partial ? intdiv($l->outstanding() + 1, 2) : $l->outstanding(), 'defective' => 0, 'reason' => null]])->all();
            if (mt_rand(1, 8) === 1) {
                $id = collect($lines)->filter(fn ($l) => $l['good'] >= 2)->keys()->shuffle()->first();
                if ($id) {
                    $bad = mt_rand(1, 2);
                    $lines[$id] = ['good' => $lines[$id]['good'] - $bad, 'defective' => $bad, 'reason' => Deliveries::DEFECT_REASONS[mt_rand(0, 2)]];
                }
            }
            Deliveries::receive($order, 'DO-'.mt_rand(10000, 99999), $lines, $this->staff['storekeeper'][0]);
        }
    }

    private function payBills(Carbon $day, int $d, int $days): void
    {
        foreach (SupplierBill::whereIn('status', ['unpaid', 'partial'])->get() as $bill) {
            // Most bills are paid a few days before they are due; a few slip and are paid late, or are still owed.
            $slip = match (crc32($bill->bill_number) % 8) {
                0 => 12, 1 => 400, default => -3
            };
            if ($bill->due_date->copy()->addDays($slip)->gt($day) || $days - $d < 2) {
                continue;
            }
            Bills::pay($bill, $bill->outstanding(), mt_rand(0, 4) ? 'transfer' : 'cheque', 'TT'.mt_rand(100000, 999999), $day->toDateString(), $this->adminId);
        }
    }

    /** Brings each battery at the branch back up to its usual level, as far as the warehouse has stock. */
    private function restock(Location $branch): void
    {
        $lines = [];
        foreach ($this->range as $i => $product) {
            $target = ($i + crc32($branch->code)) % 3 === 0 ? 6 : 3;
            $has = (int) StockBalance::where(['location_ref' => $branch->id, 'product_id' => $product->id])->value('on_hand');
            $available = (int) StockBalance::where(['location_ref' => $this->warehouse->id, 'product_id' => $product->id])->value('on_hand');
            $qty = min($target - $has, $available);
            if ($qty > 0) {
                $lines[$product->id] = $qty;
            }
        }
        if ($lines === []) {
            return;
        }
        $transfer = Transfer::create(['transfer_number' => Numbers::next(Transfer::class, 'transfer_number', 'TRF'), 'source_location_ref' => $this->warehouse->id,
            'destination_location_ref' => $branch->id, 'status' => 'requested', 'reason' => 'Weekly top-up', 'requested_at' => now()]);
        foreach ($lines as $productId => $qty) {
            $transfer->lines()->create(['product_id' => $productId, 'requested_qty' => $qty]);
        }
        Transfers::approve($transfer);
        Transfers::dispatch($transfer->fresh('lines'), [], $this->staff['storekeeper'][0]);
        Transfers::receive($transfer->fresh('lines'), $transfer->lines->mapWithKeys(fn ($l) => [$l->id => $l->dispatched_qty])->all(), $this->staff['manager'][0], null);

        // Branch reorder levels: warn when a battery is down to its last one.
        StockBalance::where('location_ref', $branch->id)->where('reorder_level', 0)->update(['reorder_level' => 1]);
    }

    private function sell(Location $branch, int $d, int $days): void
    {
        $stock = StockBalance::with('product')->where('location_ref', $branch->id)->where('on_hand', '>', 0)->get();
        if ($stock->isEmpty()) {
            return;
        }
        $balance = $stock->random();
        $product = $balance->product;
        $qty = $balance->on_hand >= 2 && mt_rand(1, 8) === 1 ? 2 : 1;
        $walkIn = mt_rand(1, 4) === 1;
        $customer = $walkIn ? Customer::where('name', 'Walk-in customer')->first() : Customer::where('name', '!=', 'Walk-in customer')->inRandomOrder()->first();
        $warranty = Warranty::where('battery_brand', self::WARRANTY_BRAND[$product->brand] ?? $product->brand)->inRandomOrder()->first();

        $invoice = Numbers::create(Invoice::class, 'invoice_number', Invoice::numberPrefix($branch->id), ['customer_id' => $customer->id,
            'vehicle_id' => $walkIn ? null : $customer->vehicles()->value('id'), 'location_ref' => $branch->id, 'status' => 'draft', 'created_by' => $this->adminId]);
        $invoice->items()->create(['product_ref' => $product->id, 'sku' => $product->sku, 'description' => $product->name, 'warranty_id' => $warranty?->id,
            'quantity' => $qty, 'unit_price' => $product->selling_price, 'discount' => mt_rand(1, 5) === 1 ? 10 * $qty : 0, 'net_amount' => 0]);

        // A few drafts are left open or cancelled, like at a real counter.
        $roll = mt_rand(1, 100);
        if ($roll <= 2) {
            Invoices::cancel($invoice);

            return;
        }
        if ($roll <= 3 && $days - $d < 3) {
            return;
        }
        Invoices::issue($invoice);
        $invoice->refresh();
        if ($roll <= 6 && $days - $d < 10) {
            // Fleet and workshop customers pay later.
            Invoices::pay($invoice, round((float) $invoice->net_total / 2, 2), 'transfer', 'IBG'.mt_rand(100000, 999999), null, $this->adminId);

            return;
        }
        $method = ['cash', 'cash', 'card', 'card', 'ewallet', 'transfer'][mt_rand(0, 5)];
        $amount = (float) $invoice->net_total;
        Invoices::pay($invoice, $amount, $method, $method === 'cash' ? null : strtoupper($method).mt_rand(10000, 99999),
            $method === 'cash' ? ceil($amount / 50) * 50 : null, $this->adminId);
        Invoices::complete($invoice->fresh());
    }

    private function expenses(Carbon $day, int $d, int $days): void
    {
        $add = function (string $category, ?string $location, string $description, float $amount, string $status = 'approved') use ($day) {
            $e = OperatingExpense::create(['category' => $category, 'location_ref' => $location, 'description' => $description, 'amount' => $amount,
                'incurred_at' => $day->toDateString(), 'reference' => strtoupper(substr($category, 0, 3)).'-'.$day->format('ymd').'-'.mt_rand(100, 999),
                'status' => 'submitted', 'submitted_by' => $this->adminId]);
            if ($status === 'approved') {
                Bills::approveExpense($e, $this->adminId);
            } elseif ($status === 'rejected') {
                Bills::rejectExpense($e, $this->adminId, 'No receipt attached. Please submit again with the receipt.');
            }
        };
        $recent = $days - $d < 5;

        if ($day->day === 1 || $d === 0) {
            $add('rent', $this->warehouse->id, 'Warehouse rent '.$day->format('F'), 6500);
            foreach ($this->branches as $branch) {
                $add('rent', $branch->id, 'Shop rent '.$day->format('F'), 2200 + crc32($branch->code) % 6 * 100);
                $add('utilities', $branch->id, 'Electricity and water '.$day->format('F'), mt_rand(380, 720));
            }
        }
        if ($day->day === 25) {
            $add('salary', Location::where('location_type', 'headquarters')->value('id'), 'Staff salaries '.$day->format('F'), 14000 + 2600 * $this->branches->count(), $recent ? 'submitted' : 'approved');
        }
        if ($d === $days) {
            $add('maintenance', $this->branches->first()->id, 'Replace shop signboard light', 850, 'submitted');
            $add('transport', $this->warehouse->id, 'Lorry tyre replacement', 1240, 'submitted');
            $add('other', $this->branches->last()->id, 'Staff lunch, no receipt', 180, 'rejected');
        }
        if (mt_rand(1, 6) === 1) {
            $branch = $this->branches->random();
            [$category, $description, $amount] = [['transport', 'Lorry fuel and toll', mt_rand(150, 420)], ['maintenance', 'Battery tester repair', mt_rand(120, 600)],
                ['marketing', 'Facebook ads', mt_rand(200, 500)], ['other', 'Office supplies', mt_rand(40, 180)]][mt_rand(0, 3)];
            $add($category, $branch->id, $description, $amount, $recent ? 'submitted' : (mt_rand(1, 12) === 1 ? 'rejected' : 'approved'));
        }
    }

    /** RM 180 for a small battery up to about RM 650 for the largest, by the size code. */
    private function price(Product $product): float
    {
        preg_match('/\d+/', (string) $product->size, $m);
        $size = (int) ($m[0] ?? 60);
        $base = $size < 30 ? 160 + $size * 6 : 120 + $size * 2.6;

        return round(min(680, max(170, $base)) / 5) * 5 + ($product->brand === 'Varta' ? 40 : 0);
    }

    private function plate(): string
    {
        $letters = 'ABCDEFGHJKLMNPRSTVWXY';

        return ['J', 'W', 'B', 'V', 'M'][mt_rand(0, 4)].$letters[mt_rand(0, 20)].$letters[mt_rand(0, 20)].' '.mt_rand(100, 9999);
    }
}
