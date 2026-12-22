<?php

namespace Tests\Feature;

use App\Filament\Widgets\LinkStatus;
use App\Filament\Widgets\SystemsOverview;
use App\Link\Outbox;
use App\Link\Refs;
use App\Link\Sync;
use App\Models\Logins;
use App\Systems\Accounting\Filament\Resources\SupplierBills\Pages\ManageSupplierBills;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Inventory\Actions\Transfers;
use App\Systems\Inventory\Filament\Resources\IncomingOrders\Pages\ManageIncomingOrders;
use App\Systems\Inventory\Models\IncomingOrder;
use App\Systems\Inventory\Models\Product;
use App\Systems\Inventory\Models\StockBalance;
use App\Systems\Inventory\Models\StockMovement;
use App\Systems\Inventory\Models\Transfer;
use App\Systems\Procurement\Actions\SupplierPrices;
use App\Systems\Procurement\Filament\Resources\PurchaseOrders\Pages\ManagePurchaseOrders;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\Supplier;
use App\Systems\Sales\Actions\Invoices;
use App\Systems\Sales\Filament\Pages\NewSale;
use App\Systems\Sales\Filament\Resources\Invoices\Pages\ManageInvoices;
use App\Systems\Sales\Models\Customer;
use App\Systems\Sales\Models\Invoice;
use App\Systems\Sales\Models\Warranty;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** The five systems working together: buy → receive → stock → sell → bill, through the data link. */
class SystemsFlowTest extends TestCase
{
    private const WAREHOUSE = 'c17edd88-9e88-5cf5-b79d-02f0293a2ad4';

    private string $branch;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Logins\HqUser::create(['name' => 'Aina', 'email' => 'aina@test.my', 'password' => 'secret123', 'role' => 'admin']);
        $this->syncAll();
        $this->branch = DB::connection('hq')->table('locations')->where('location_type', 'branch')->orderBy('code')->value('id');
        $this->product = Product::where('sku', 'AM-NS60')->firstOrFail();
        $this->product->update(['selling_price' => 250]);
    }

    private function login(string $system): void
    {
        Filament::setCurrentPanel(Filament::getPanel($system));
        $model = ['procurement' => Logins\ProcurementUser::class, 'inventory' => Logins\InventoryUser::class,
            'sales' => Logins\SalesUser::class, 'accounting' => Logins\AccountingUser::class][$system];
        // The HQ staff member was copied to every system by the sync.
        $this->actingAs($model::where('email', 'aina@test.my')->firstOrFail(), $system);
    }

    public function test_lists_and_logins_are_copied_from_their_owners(): void
    {
        foreach (['procurement', 'inventory', 'sales', 'accounting'] as $system) {
            $this->assertSame(39, Refs::query($system, 'location')->count(), "$system locations");
            $this->assertTrue(DB::connection($system)->table('users')->where('email', 'aina@test.my')->exists(), "$system staff login");
        }
        $this->assertSame(124, Refs::query('procurement', 'product')->count());
        $this->assertSame(124, Refs::query('sales', 'product')->count());
        Sync::run('sales');
        Refs::forget();
        $this->assertSame('250.00', Refs::get('sales', 'product', $this->product->id)->payload['selling_price']);

        Supplier::create(['name' => 'Amaron Malaysia', 'payment_terms_days' => 45]);
        Sync::run('accounting');
        $this->assertSame(['Amaron Malaysia'], array_values(Refs::options('accounting', 'supplier')));

        // HQ switches a location off: the others keep it, inactive.
        DB::connection('hq')->table('locations')->where('id', $this->branch)->update(['active' => false]);
        Sync::run('sales');
        $this->assertFalse(Refs::query('sales', 'location')->find($this->branch)->active);
    }

    public function test_buy_receive_sell_and_bill(): void
    {
        $supplier = Supplier::create(['name' => 'Amaron Malaysia', 'payment_terms_days' => 45]);
        SupplierPrices::set($supplier, $this->product->id, 180);

        // Procurement: purchase order for the warehouse, through the screen.
        $this->login('procurement');
        Livewire::test(ManagePurchaseOrders::class)->callAction('create', [
            'supplier_id' => $supplier->id, 'location_ref' => self::WAREHOUSE,
            'lines' => [['product_ref' => $this->product->id, 'ordered_qty' => 10, 'unit_cost' => 180]],
        ])->assertHasNoActionErrors();
        $po = PurchaseOrder::firstOrFail();
        $line = $po->lines()->firstOrFail();

        Livewire::test(ManagePurchaseOrders::class)
            ->callAction(TestAction::make('order')->table($po))
            ->assertHasNoActionErrors();

        // Inventory: the order waits at the warehouse; 6 arrive and are received there.
        $this->login('inventory');
        $incoming = IncomingOrder::findOrFail($po->id);
        Livewire::test(ManageIncomingOrders::class)
            ->callAction(TestAction::make('receive')->table($incoming), ['supplier_document' => 'DO-5521',
                'lines' => [$line->id => ['good' => 6, 'defective' => 0, 'reason' => null]]])
            ->assertHasNoActionErrors();
        $this->assertSame('partially_received', $po->fresh()->status);

        // Inventory got the stock at the warehouse, at the purchase cost.
        $balance = StockBalance::where(['location_ref' => self::WAREHOUSE, 'product_id' => $this->product->id])->firstOrFail();
        $this->assertSame(6, $balance->on_hand);
        $this->assertEquals(180, (float) $balance->avg_cost);
        // Accounting got the receipt, with its bill.
        $this->assertSame(1, Refs::query('accounting', 'receipt')->count());
        $this->assertSame(1, SupplierBill::count());

        // Inventory: move 4 batteries to the branch.
        $transfer = Transfer::create(['transfer_number' => 'TRF-1', 'source_location_ref' => self::WAREHOUSE,
            'destination_location_ref' => $this->branch, 'status' => 'requested', 'requested_at' => now()]);
        $tl = $transfer->lines()->create(['product_id' => $this->product->id, 'requested_qty' => 4]);
        Transfers::approve($transfer);
        Transfers::dispatch($transfer->fresh(), [$tl->id => 4], 'Ali');
        Transfers::receive($transfer->fresh(), [$tl->id => 4], 'Siti', null);
        $this->assertSame(2, $balance->fresh()->on_hand);
        $this->assertSame(4, StockBalance::where(['location_ref' => $this->branch, 'product_id' => $this->product->id])->value('on_hand'));

        // Sales: invoice at the branch, through the screen; the price comes from Inventory.
        $customer = Customer::create(['name' => 'Encik Rahman', 'phone' => '012-3456789']);
        $warranty = Warranty::where('battery_brand', 'Amaron')->firstOrFail();
        $this->login('sales');
        Livewire::test(ManageInvoices::class)->callAction('create', [
            'customer_id' => $customer->id, 'location_ref' => $this->branch,
            'items' => [['product_ref' => $this->product->id, 'sku' => 'AM-NS60', 'description' => 'Amaron NS60', 'quantity' => 1,
                'unit_price' => 250, 'discount' => 10, 'warranty_id' => $warranty->id]],
        ])->assertHasNoActionErrors();
        $invoice = Invoice::firstOrFail();
        $this->assertEquals(240, (float) $invoice->net_total);

        Livewire::test(ManageInvoices::class)
            ->callAction(TestAction::make('issue')->table($invoice))
            ->callAction(TestAction::make('pay')->table($invoice), ['amount' => 240, 'method' => 'cash', 'tendered' => 250])
            ->callAction(TestAction::make('complete')->table($invoice))
            ->assertHasNoActionErrors();
        $invoice->refresh();
        $this->assertSame('completed', $invoice->status);
        $this->assertNotNull($invoice->items()->first()->warranty_expires_at);
        // Inventory took the battery out of the branch's stock.
        $this->assertSame(3, StockBalance::where(['location_ref' => $this->branch, 'product_id' => $this->product->id])->value('on_hand'));
        $this->assertSame(1, StockMovement::where(['movement_type' => 'sale', 'source_ref' => $invoice->id])->count());

        // Accounting: the delivery's bill is there already (RM 180 x 6, due in 45 days); pay it.
        $this->login('accounting');
        $bill = SupplierBill::firstOrFail();
        $this->assertSame(['DO-5521', '1080.00', 'unpaid'], [$bill->bill_number, $bill->amount, $bill->status]);
        $this->assertSame(today()->addDays(45)->toDateString(), $bill->due_date->toDateString());
        Livewire::test(ManageSupplierBills::class)
            ->callAction(TestAction::make('pay')->table($bill), ['amount' => 1080, 'method' => 'transfer', 'paid_at' => today()->toDateString()])
            ->assertHasNoActionErrors();
        $this->assertSame('paid', $bill->fresh()->status);
    }

    public function test_new_sale_screen_records_the_whole_sale(): void
    {
        StockBalance::create(['location_ref' => $this->branch, 'product_id' => $this->product->id, 'on_hand' => 3]);
        $this->syncAll();
        $this->login('sales');
        $sale = fn (int $qty, array $extra = []) => Livewire::test(NewSale::class)
            ->set('data.location_ref', $this->branch)->set('data.walk_in', true)
            ->set('data.items', [['product_ref' => $this->product->id, 'quantity' => $qty, 'unit_price' => 250, 'discount' => 0]])
            ->set('data.method', 'cash')->set('data.tendered', 300 * $qty)
            ->fill($extra ? collect($extra)->mapWithKeys(fn ($v, $k) => ["data.$k" => $v])->all() : [])
            ->call('complete');

        // Branch has 3: asking for 5 is refused with the stock Inventory reports.
        $sale(5)->assertNotified('Not done');
        $this->assertSame(0, Invoice::count());

        $sale(2)->assertHasNoErrors();
        $invoice = Invoice::firstOrFail();
        $this->assertSame('completed', $invoice->status);
        $this->assertEquals(500, (float) $invoice->paid_total);
        $this->assertSame('Walk-in customer', $invoice->customer->name);
        $this->assertSame(1, StockBalance::where('location_ref', $this->branch)->value('on_hand'));

        // A fleet customer pays later: the invoice stays open with a balance.
        $sale(1, ['pay_later' => true, 'amount' => 0])->assertHasNoErrors();
        $later = Invoice::latest('created_at')->where('status', 'issued')->firstOrFail();
        $this->assertEquals(250, $later->balance());
        $this->assertSame(0, StockBalance::where('location_ref', $this->branch)->value('on_hand'));
    }

    public function test_each_branch_account_works_for_its_own_branch(): void
    {
        $other = DB::connection('hq')->table('locations')->where('location_type', 'branch')->where('id', '!=', $this->branch)->orderBy('code')->value('id');
        foreach ([[$this->branch, 'ali@test.my'], [$other, 'mei@test.my']] as [$location, $email]) {
            Logins\HqUser::create(['name' => $email, 'email' => $email, 'password' => 'secret123', 'role' => 'cashier', 'location_id' => $location]);
            StockBalance::create(['location_ref' => $location, 'product_id' => $this->product->id, 'on_hand' => 5]);
        }
        $this->syncAll();
        $cashier = fn (string $email) => tap(Logins\SalesUser::where('email', $email)->firstOrFail(), function ($user) {
            Filament::setCurrentPanel(Filament::getPanel('sales'));
            $this->actingAs($user, 'sales');
        });

        // Ali's account belongs to the first branch: even if another branch is sent, the sale is his branch's.
        $cashier('ali@test.my');
        Livewire::test(NewSale::class)->assertSet('data.location_ref', $this->branch)
            ->set('data.location_ref', $other)->set('data.walk_in', true)
            ->set('data.items', [['product_ref' => $this->product->id, 'quantity' => 1, 'unit_price' => 250, 'discount' => 0]])
            ->set('data.method', 'card')->call('complete')->assertHasNoErrors();
        $cashier('mei@test.my');
        Livewire::test(NewSale::class)->set('data.walk_in', true)
            ->set('data.items', [['product_ref' => $this->product->id, 'quantity' => 2, 'unit_price' => 250, 'discount' => 0]])
            ->set('data.method', 'cash')->call('complete')->assertHasNoErrors();

        $ali = Invoice::where('location_ref', $this->branch)->sole();
        $mei = Invoice::where('location_ref', $other)->sole();
        $this->assertSame(4, StockBalance::where('location_ref', $this->branch)->value('on_hand'));
        $this->assertSame(3, StockBalance::where('location_ref', $other)->value('on_hand'));
        // Numbers carry the branch, so branches never share a counter.
        $this->assertNotSame(substr($ali->invoice_number, 0, -3), substr($mei->invoice_number, 0, -3));
        $this->assertStringEndsWith('-001', $mei->invoice_number);

        // Each cashier sees only their branch; a manager sees both.
        Livewire::test(ManageInvoices::class)->assertCanSeeTableRecords([$mei])->assertCanNotSeeTableRecords([$ali]);
        $this->login('sales');
        Livewire::test(ManageInvoices::class)->assertCanSeeTableRecords([$ali, $mei]);
    }

    public function test_events_wait_while_a_system_is_offline_and_arrive_later(): void
    {
        StockBalance::create(['location_ref' => $this->branch, 'product_id' => $this->product->id, 'on_hand' => 5]);
        $customer = Customer::create(['name' => 'Walk-in']);
        $invoice = Invoice::create(['invoice_number' => 'INV-1', 'customer_id' => $customer->id, 'location_ref' => $this->branch, 'status' => 'draft']);
        $invoice->items()->create(['product_ref' => $this->product->id, 'sku' => 'AM-NS60', 'description' => 'Amaron NS60', 'quantity' => 2, 'unit_price' => 250, 'net_amount' => 0]);

        // Inventory's computer is switched off.
        config(['autobattery.systems' => ['hq', 'procurement', 'sales', 'accounting'], 'autobattery.urls.inventory' => 'http://127.0.0.1:9']);
        Invoices::issue($invoice);
        $this->assertSame('issued', $invoice->fresh()->status, 'the sale is not blocked');
        $this->assertSame(1, Outbox::waiting('sales'));
        $this->assertSame(5, StockBalance::where('location_ref', $this->branch)->value('on_hand'));

        // Inventory is back: the next sync delivers the event, once.
        config(['autobattery.systems' => ['hq', 'procurement', 'inventory', 'sales', 'accounting']]);
        DB::connection('sales')->table('link_outbox')->update(['next_attempt_at' => null]);
        Sync::run('sales');
        Sync::run('sales');
        $this->assertSame(0, Outbox::waiting('sales'));
        $this->assertSame(3, StockBalance::where('location_ref', $this->branch)->value('on_hand'));

        // Cancelling puts the stock back.
        Invoices::cancel($invoice->fresh());
        $this->assertSame(5, StockBalance::where('location_ref', $this->branch)->value('on_hand'));
    }

    public function test_link_endpoint_needs_the_token(): void
    {
        $this->postJson('/link/hq/feed.locations')->assertUnauthorized();
        $this->withToken('test-token')->postJson('/link/hq/feed.locations')->assertOk()->assertJsonCount(39, 'records');
        $this->withToken('test-token')->postJson('/link/sales/summary')->assertOk()->assertJsonStructure(['metrics', 'waiting_events']);
    }

    public function test_dashboards_show_link_status_and_all_systems(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('hq'));
        Livewire::test(SystemsOverview::class)->assertSee('Inventory')->assertSee('Stock value')->assertDontSee('offline');
        $this->login('sales');
        Livewire::test(LinkStatus::class)->assertSee('locations')->assertSee('products')
            ->call('syncNow')->assertNotified('Sync finished');
    }
}
