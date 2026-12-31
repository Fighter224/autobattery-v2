<?php

namespace Tests\Feature;

use App\Backup\Backup;
use App\Backup\Seal;
use App\Database\Triggers;
use App\Models\Logins\HqUser;
use App\Support\SystemReport;
use App\Support\Systems;
use App\Systems\Accounting\Actions\Bills;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Hq\Filament\Resources\Staff\Pages\ManageStaff;
use App\Systems\Inventory\Models\Product;
use App\Systems\Inventory\Models\StockBalance;
use App\Systems\Sales\Models\Customer;
use App\Systems\Sales\Models\Invoice;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** What each system's database does by itself, the reports of the stored procedures, error pages and encrypted backups. */
class DatabaseProgramsTest extends TestCase
{
    private const HERE = '11111111-1111-4111-8111-111111111111';

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        // Never touch real backups: each test has its own storage folder.
        $this->storage = sys_get_temp_dir().'/autobattery-test-'.uniqid();
        File::ensureDirectoryExists($this->storage.'/framework/views');
        $this->app->useStoragePath($this->storage);
        config(['view.compiled' => $this->storage.'/framework/views']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function insert(string $system, string $table, array $row): string
    {
        $row += ['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()];
        DB::connection($system)->table($table)->insert($row);

        return $row['id'];
    }

    private function refused(string $system, string $table, string $id, array $changes, string $why): void
    {
        foreach (['update', 'delete'] as $do) {
            try {
                DB::connection($system)->table($table)->where('id', $id)->$do($do === 'update' ? $changes : null);
                $this->fail("$system.$table: $do was accepted");
            } catch (QueryException $e) {
                $this->assertStringContainsString(Triggers::MARK.$why, $e->getMessage());
            }
        }
        $this->assertTrue(DB::connection($system)->table($table)->where('id', $id)->exists());
    }

    public function test_inventory_a_movement_changes_the_stock_and_stays(): void
    {
        $product = Product::value('id');
        $move = fn (int $qty, ?float $cost) => $this->insert('inventory', 'stock_movements', ['location_ref' => self::HERE, 'product_id' => $product,
            'movement_type' => 'adjustment', 'quantity' => $qty, 'unit_cost' => $cost, 'source_ref' => (string) Str::uuid(), 'occurred_at' => now()]);
        $stock = fn () => StockBalance::where(['location_ref' => self::HERE, 'product_id' => $product])->sole();
        $move(10, 100); // no stock row yet: the trigger makes it
        $this->assertSame([10, '100.0000'], [$stock()->on_hand, $stock()->avg_cost]);
        $move(5, 130);
        $move(-3, null);
        $this->assertSame([12, '110.0000'], [$stock()->on_hand, $stock()->avg_cost]);
        $id = $move(-15, null);
        $move(4, 90); // from below zero the average starts again
        $this->assertSame([1, '90.0000'], [$stock()->on_hand, $stock()->avg_cost]);
        $this->refused('inventory', 'stock_movements', $id, ['quantity' => 1], 'A stock movement cannot be');
    }

    public function test_sales_and_accounting_a_payment_marks_what_it_pays(): void
    {
        $customer = Customer::create(['name' => 'Ali']);
        $invoice = Invoice::create(['invoice_number' => 'INV-1', 'customer_id' => $customer->id, 'location_ref' => self::HERE, 'status' => 'issued', 'net_total' => 300]);
        $pay = fn (float $amount) => $this->insert('sales', 'payments', ['invoice_id' => $invoice->id, 'amount' => $amount, 'method' => 'cash', 'paid_at' => now()]);
        $pay(100);
        $this->assertSame(['partial', '100.00'], [$invoice->refresh()->payment_status, $invoice->paid_total]);
        $id = $pay(200);
        $this->assertSame(['paid', '300.00'], [$invoice->refresh()->payment_status, $invoice->paid_total]);
        $this->refused('sales', 'payments', $id, ['amount' => 1], 'A payment cannot be');

        $bill = SupplierBill::create(['supplier_ref' => self::HERE, 'bill_number' => 'B-1', 'bill_date' => today(), 'due_date' => today(), 'amount' => 500]);
        $id = $this->insert('accounting', 'supplier_payments', ['supplier_bill_id' => $bill->id, 'amount' => 500, 'method' => 'cash', 'paid_at' => today()]);
        $this->assertSame(['paid', '500.00'], [$bill->refresh()->status, $bill->paid_amount]);
        $this->refused('accounting', 'supplier_payments', $id, ['amount' => 1], 'A supplier payment cannot be');
    }

    public function test_procurement_received_units_change_the_order(): void
    {
        $supplier = $this->insert('procurement', 'suppliers', ['name' => 'Varta']);
        $po = $this->insert('procurement', 'purchase_orders', ['po_number' => 'PO-1', 'supplier_id' => $supplier, 'location_ref' => self::HERE, 'status' => 'ordered']);
        $lines = array_map(fn () => $this->insert('procurement', 'purchase_order_lines', ['purchase_order_id' => $po, 'product_ref' => (string) Str::uuid(), 'ordered_qty' => 5, 'unit_cost' => 10]), [1, 2]);
        $status = function (string $line, int $received) use ($po) {
            DB::connection('procurement')->table('purchase_order_lines')->where('id', $line)->update(['received_qty' => $received]);

            return DB::connection('procurement')->table('purchase_orders')->where('id', $po)->value('status');
        };
        $this->assertSame(['partially_received', 'partially_received', 'received'], [$status($lines[0], 2), $status($lines[0], 5), $status($lines[1], 5)]);
        $id = $this->insert('procurement', 'receipts', ['receipt_number' => 'GRN-1', 'purchase_order_id' => $po, 'supplier_document' => 'D', 'total_cost' => 100, 'received_at' => now()]);
        $this->refused('procurement', 'receipts', $id, ['total_cost' => 1], 'A goods received note cannot be');
    }

    public function test_hq_keeps_one_admin_and_the_admin_flag_follows_the_role(): void
    {
        $admin = HqUser::create(['name' => 'Aina', 'email' => 'aina@test.my', 'password' => 'secret123', 'role' => 'admin']);
        $this->assertTrue($admin->refresh()->is_admin);
        foreach ([['active' => false], ['role' => 'cashier']] as $change) {
            $this->refused('hq', 'users', (string) $admin->id, $change, 'At least one active admin is needed.');
        }
        // On the page: a message, not an error.
        Filament::setCurrentPanel(Filament::getPanel('hq'));
        $this->actingAs($admin, 'hq');
        Livewire::test(ManageStaff::class)->callAction(TestAction::make('edit')->table($admin), ['role' => 'cashier'])->assertNotified('Not done');
        $this->assertSame('admin', $admin->refresh()->role);

        HqUser::create(['name' => 'Ben', 'email' => 'ben@test.my', 'password' => 'secret123', 'role' => 'admin']);
        Livewire::test(ManageStaff::class)->callAction(TestAction::make('edit')->table($admin), ['role' => 'cashier'])->assertNotified('Saved');
        $this->assertSame(['cashier', false], [$admin->refresh()->role, $admin->is_admin]);
    }

    /** The reports against the same figures worked out in PHP, and every page and paper of them opens. */
    public function test_reports_add_up(): void
    {
        HqUser::create(['name' => 'Aina', 'email' => 'aina@test.my', 'password' => 'secret123', 'role' => 'admin']);
        $this->syncAll();
        $this->artisan('autobattery:demo', ['--days' => 20, '--branches' => 2])->assertSuccessful();
        $bill = SupplierBill::where('status', 'unpaid')->first();
        Bills::pay($bill, $bill->outstanding(), 'transfer', null, today()->toDateString(), null);
        $choices = ['from' => now()->subDays(60)->toDateString(), 'to' => today()->toDateString()];
        $sum = fn (string $system, string $table, string $column, array $where = []) => (float) DB::connection($system)->table($table)->where($where)->sum($column);
        $expected = [
            'hq' => ['staff' => (float) HqUser::whereNotNull('location_id')->where('active', true)->count()],
            'procurement' => ['bought' => $sum('procurement', 'receipts', 'total_cost')],
            'inventory' => ['on_hand' => $sum('inventory', 'stock_balances', 'on_hand'), 'received' => $sum('inventory', 'stock_movements', 'quantity', ['movement_type' => 'receipt'])],
            'sales' => ['sales' => (float) Invoice::whereIn('status', ['issued', 'completed'])->sum('net_total')],
            'accounting' => ['billed' => $sum('accounting', 'supplier_bills', 'amount', ['kind' => 'goods']), 'paid' => $sum('accounting', 'supplier_payments', 'amount')],
        ];
        foreach (Systems::ALL as $system) {
            Filament::setCurrentPanel(Filament::getPanel($system));
            $this->actingAs($this->person($system, 'aina@test.my'), $system);
            $report = SystemReport::make($system, $choices);
            $totals = array_combine(array_keys($report['headings']), $report['totals']);
            foreach ($expected[$system] as $column => $value) {
                $this->assertGreaterThan(0, $value, "$system $column");
                $this->assertEqualsWithDelta($value, (float) str_replace(',', '', $totals[$column]), 0.01, "$system $column");
            }
            $this->get("/$system/report")->assertOk()->assertSee($report['title']);
            $this->get("/print/$system/report?".http_build_query($choices))->assertOk()->assertSee('Total');
        }
    }

    public function test_a_cashier_only_gets_their_own_branch(): void
    {
        [$mine, $other] = DB::connection('hq')->table('locations')->where('location_type', 'branch')->limit(2)->pluck('id')->all();
        $this->actingAs($this->person('sales', 'cashier@test.my', ['role' => 'cashier', 'location_id' => $mine]), 'sales');
        Filament::setCurrentPanel(Filament::getPanel('sales'));
        $this->assertSame([$mine], array_keys(SystemReport::locations('sales')));
        $customer = Customer::create(['name' => 'Ali']);
        foreach ([$mine => 'MINE', $other => 'OTHER'] as $branch => $sku) {
            $invoice = Invoice::create(['invoice_number' => $sku, 'customer_id' => $customer->id, 'location_ref' => $branch, 'status' => 'issued', 'issued_at' => now()]);
            $invoice->items()->create(['product_ref' => (string) Str::uuid(), 'sku' => $sku, 'description' => $sku, 'quantity' => 1, 'unit_price' => 1, 'net_amount' => 1]);
        }
        $this->get('/print/sales/report?location='.$other)->assertOk()->assertSee('MINE')->assertDontSee('OTHER');
        $this->get('/print/hq/report')->assertForbidden();
    }

    public function test_a_backup_is_encrypted_and_comes_back_without_counting_twice(): void
    {
        $product = Product::value('id');
        $this->insert('inventory', 'stock_movements', ['location_ref' => self::HERE, 'product_id' => $product, 'movement_type' => 'receipt', 'quantity' => 10,
            'unit_cost' => 100, 'source_ref' => 'a', 'occurred_at' => now()]);
        $gz = Backup::snapshot('inventory');
        $this->assertFalse(@gzdecode($gz));
        $this->assertStringStartsWith('SQLite format 3', gzdecode(Seal::open($gz)));
        Backup::apply('inventory', $gz, 'Test');
        $this->assertSame(10, StockBalance::where('product_id', $product)->sole()->on_hand);
        // Still working after the restore, and a backup from before backups were encrypted opens too.
        $this->insert('inventory', 'stock_movements', ['location_ref' => self::HERE, 'product_id' => $product, 'movement_type' => 'sale', 'quantity' => -1, 'source_ref' => 'b', 'occurred_at' => now()]);
        $this->assertSame(9, StockBalance::where('product_id', $product)->sole()->on_hand);
        Backup::apply('inventory', Seal::open($gz), 'Test');
        $this->assertSame(10, StockBalance::where('product_id', $product)->sole()->on_hand);

        config(['autobattery.link_token' => 'another']);
        $this->expectExceptionMessage('another LINK_TOKEN');
        Backup::apply('inventory', $gz, 'Test');
    }

    public function test_error_pages_say_what_to_do_and_show_no_details(): void
    {
        config(['app.debug' => false]);
        Route::get('/sales/broken', fn () => throw new \RuntimeException('secret detail'))->middleware('web');
        Route::get('/sales/no-database', fn () => throw new QueryException('sales', 'select 1', [], new \PDOException('SQLSTATE[HY000] [2002] Connection refused')));
        $this->get('/sales/broken')->assertStatus(500)->assertSee('Something went wrong')->assertSee('Back to Sales')->assertDontSee('secret detail');
        $this->get('/sales/no-database')->assertStatus(503)->assertSee('database can', false)->assertDontSee('SQLSTATE');
        $this->get('/inventory/nothing-here')->assertNotFound()->assertSee('Page not found')->assertSee('Back to Inventory');
    }
}
