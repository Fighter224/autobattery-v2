<?php

namespace Tests\Feature;

use App\Filament\Widgets\LinkStatus;
use App\Filament\Widgets\SystemsOverview;
use App\Link\Outbox;
use App\Link\Refs;
use App\Link\Sync;
use App\Models\Logins;
use App\Systems\Accounting\Actions\Bills;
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
use App\Systems\Sales\Filament\Resources\Invoices\InvoiceResource;
use App\Systems\Sales\Filament\Resources\Invoices\Pages\ManageInvoices;
use App\Systems\Sales\Models\Customer;
use App\Systems\Sales\Models\Invoice;
use App\Systems\Sales\Models\Warranty;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** The five systems working together: buy → receive → stock → sell → bill, through the data link. */
class SystemsFlowTest extends TestCase
{
    private const WAREHOUSE = '84c14b20-2699-5bb1-beb4-fca8c0c3d344';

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
        $this->actingAs($model::byEmail('aina@test.my'), $system);
    }

    public function test_lists_are_read_from_their_owners_and_never_saved(): void
    {
        foreach (['procurement', 'inventory', 'sales', 'accounting'] as $system) {
            $this->assertCount(39, Refs::all($system, 'location'), "$system locations");
        }
        $this->assertCount(124, Refs::all('sales', 'product'));
        $this->assertSame('250.00', Refs::get('sales', 'product', $this->product->id)->payload['selling_price']);

        // A change at the owner shows straight away, without any sync.
        $this->product->update(['selling_price' => 260]);
        $this->assertSame('260.00', Refs::get('sales', 'product', $this->product->id)->payload['selling_price']);
        $supplier = Supplier::create(['name' => 'Amaron Malaysia', 'payment_terms_days' => 45]);
        $this->assertSame(['Amaron Malaysia'], array_values(Refs::options('accounting', 'supplier')));

        // The owner is off: nothing is left to show here.
        config(['autobattery.pretend_offline' => ['procurement', 'hq']]);
        $this->assertSame([], Refs::options('accounting', 'supplier'));
        $this->assertSame('Procurement is offline', Refs::name('accounting', 'supplier', $supplier->id));
        $this->assertSame('HQ is offline', Refs::name('sales', 'location', $this->branch));
        config(['autobattery.pretend_offline' => []]);
        $this->assertSame('Amaron Malaysia', Refs::name('accounting', 'supplier', $supplier->id));
    }

    /** With one worker per computer, asking back the system that is waiting for the answer would hang. */
    public function test_an_answer_never_asks_a_third_system(): void
    {
        StockBalance::create(['location_ref' => $this->branch, 'product_id' => $this->product->id, 'on_hand' => 5]);
        config(['autobattery.systems' => ['inventory'], 'autobattery.urls.hq' => 'http://hq.test']);
        Http::fake();
        $answer = $this->withToken('test-token')->postJson('/link/inventory/table', ['name' => 'stock'])->assertOk()->json();
        Http::assertNothingSent();
        $this->assertStringContainsString('{{ref:location:'.strtolower($this->branch).'}}', json_encode($answer));
        config(['autobattery.systems' => ['hq', 'procurement', 'inventory', 'sales', 'accounting']]);
        $name = DB::connection('hq')->table('locations')->where('id', $this->branch)->value('name');
        $this->assertStringContainsString($name, json_encode(Refs::fill($answer)));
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
                'lines' => [$line->id => ['arrived' => 6, 'defective' => 0, 'reason' => null]]])
            ->assertHasNoActionErrors();
        $this->assertSame('partially_received', $po->fresh()->status);

        // Inventory got the stock at the warehouse, at the purchase cost.
        $balance = StockBalance::where(['location_ref' => self::WAREHOUSE, 'product_id' => $this->product->id])->firstOrFail();
        $this->assertSame(6, $balance->on_hand);
        $this->assertEquals(180, (float) $balance->avg_cost);
        // Accounting got the receipt, with its bill.
        $this->assertStringStartsWith('GRN-', Refs::get('accounting', 'receipt', SupplierBill::sole()->receipt_ref)->code);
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
            ->callAction(TestAction::make('pay')->table($invoice), ['method' => 'cash', 'tendered' => 250])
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
            ->callAction(TestAction::make('pay')->table($bill), ['method' => 'transfer', 'paid_at' => today()->toDateString()])
            ->assertHasNoActionErrors();
        $this->assertSame(['paid', '1080.00'], [$bill->fresh()->status, $bill->fresh()->paid_amount]);

        // Supplier bills are paid in full only. One part paid before that rule is listed under Unpaid, and paying it takes the rest.
        $bill = SupplierBill::create(['bill_number' => 'DO-OLD', 'status' => 'unpaid', 'paid_amount' => 0] + $bill->only(['supplier_ref', 'bill_date', 'due_date', 'amount', 'kind']));
        try {
            Bills::pay($bill, 500, 'transfer', null, today()->toDateString(), null);
            $this->fail('A part payment was accepted.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('paid in full: RM 1,080.00', $e->getMessage());
        }
        $bill->update(['status' => 'partial', 'paid_amount' => 80]);
        Livewire::test(ManageSupplierBills::class)->set('activeTab', 'unpaid')->assertCanSeeTableRecords([$bill])
            ->callAction(TestAction::make('pay')->table($bill), ['method' => 'transfer', 'paid_at' => today()->toDateString()])->assertHasNoActionErrors();
        $this->assertSame(['paid', '1080.00', '1000.00'], [$bill->fresh()->status, $bill->fresh()->paid_amount, $bill->payments()->sole()->amount]);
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
        $sale(5)->assertHasErrors()->assertSee('Only 3 in stock at this branch.');
        // Two lines of the same battery count together.
        $line = ['product_ref' => $this->product->id, 'quantity' => 2, 'unit_price' => 250, 'discount' => 0];
        $sale(1, ['items' => [$line, $line]])->assertHasErrors();
        // A battery the branch does not have cannot be chosen.
        $none = Product::where('id', '!=', $this->product->id)->firstOrFail();
        $sale(1, ['items' => [['product_ref' => $none->id] + $line]])->assertHasErrors()->assertSee('Out of stock at this branch.');
        $this->assertSame(0, Invoice::count());

        $done = $sale(2)->assertHasNoErrors();
        $invoice = Invoice::firstOrFail();
        $done->assertRedirect(InvoiceResource::openUrl($invoice)); // the invoice opens by itself
        parse_str(parse_url(InvoiceResource::openUrl($invoice), PHP_URL_QUERY), $query);
        Livewire::withQueryParams($query)->test(ManageInvoices::class)->call('mountDefaultActions')->assertMountedActionModalSee([$invoice->invoice_number, 'Fully paid', 'No warranty']);
        $this->assertSame('completed', $invoice->status);
        $this->assertEquals(500, (float) $invoice->paid_total);
        $this->assertSame('Walk-in customer', $invoice->customer->name);
        $this->assertSame(1, StockBalance::where('location_ref', $this->branch)->value('on_hand'));

        // A fleet customer pays later: the invoice stays open with a balance.
        // Sending an amount changes nothing: Sales takes no part payments.
        $sale(1, ['pay_later' => true, 'amount' => 100])->assertHasNoErrors();
        $later = Invoice::latest('created_at')->where('status', 'issued')->firstOrFail();
        $this->assertEquals(250, $later->balance());
        $this->assertSame(0, StockBalance::where('location_ref', $this->branch)->value('on_hand'));
        foreach ([100, 249.99, 250.01, 0] as $amount) {
            try {
                Invoices::pay($later, $amount, 'cash', null, null, null);
                $this->fail("RM $amount was accepted");
            } catch (ValidationException $e) {
                $this->assertStringContainsString('paid in full: RM 250.00', $e->getMessage());
            }
        }
        Livewire::test(ManageInvoices::class)->callAction(TestAction::make('pay')->table($later), ['method' => 'cash', 'tendered' => 300])->assertHasNoActionErrors()
            ->assertRedirect(InvoiceResource::openUrl($later));
        $this->assertSame(['paid', 0.0], [$later->fresh()->payment_status, $later->fresh()->balance()]);

        // An invoice part paid before this rule can still be settled: the rest is taken.
        $later->fresh()->update(['paid_total' => 100, 'payment_status' => 'partial']);
        Invoices::pay($later->fresh(), 150, 'cash', null, null, null);
        $this->assertSame('paid', $later->fresh()->payment_status);
    }

    public function test_a_draft_invoice_is_not_issued_without_stock(): void
    {
        $balance = StockBalance::create(['location_ref' => $this->branch, 'product_id' => $this->product->id, 'on_hand' => 1]);
        $this->syncAll();
        $invoice = Invoice::create(['invoice_number' => 'INV-D', 'customer_id' => Customer::create(['name' => 'Fleet'])->id, 'location_ref' => $this->branch, 'status' => 'draft']);
        $invoice->items()->create(['product_ref' => $this->product->id, 'sku' => 'AM-NS60', 'description' => 'Amaron NS60', 'quantity' => 2, 'unit_price' => 250, 'net_amount' => 0]);
        $this->login('sales');
        $issue = fn () => Livewire::test(ManageInvoices::class)->callAction(TestAction::make('issue')->table($invoice));

        $issue()->assertNotified('Not done');
        $this->assertSame(['draft', 1], [$invoice->fresh()->status, $balance->fresh()->on_hand]);

        $balance->update(['on_hand' => 2]);
        $issue();
        $this->assertSame(['issued', 0], [$invoice->fresh()->status, $balance->fresh()->on_hand]);
    }

    public function test_each_branch_account_works_for_its_own_branch(): void
    {
        $other = DB::connection('hq')->table('locations')->where('location_type', 'branch')->where('id', '!=', $this->branch)->orderBy('code')->value('id');
        foreach ([[$this->branch, 'ali@test.my'], [$other, 'mei@test.my']] as [$location, $email]) {
            Logins\HqUser::create(['name' => $email, 'email' => $email, 'password' => 'secret123', 'role' => 'cashier', 'location_id' => $location]);
            StockBalance::create(['location_ref' => $location, 'product_id' => $this->product->id, 'on_hand' => 5]);
        }
        $this->syncAll();
        $cashier = fn (string $email) => tap(Logins\SalesUser::byEmail($email), function ($user) {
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

    public function test_draft_invoice_is_always_for_the_cashiers_own_branch(): void
    {
        $other = DB::connection('hq')->table('locations')->where('location_type', 'branch')->where('id', '!=', $this->branch)->orderBy('code')->value('id');
        Logins\HqUser::create(['name' => 'Ali', 'email' => 'ali@test.my', 'password' => 'secret123', 'role' => 'cashier', 'location_id' => $this->branch]);
        Logins\HqUser::create(['name' => 'Nobody', 'email' => 'nobranch@test.my', 'password' => 'secret123', 'role' => 'cashier']);
        $this->syncAll();
        $signIn = function (string $email) {
            Filament::setCurrentPanel(Filament::getPanel('sales'));
            $this->actingAs(Logins\SalesUser::byEmail($email), 'sales');
        };
        $form = ['customer_id' => Customer::create(['name' => 'Fleet'])->id, 'location_ref' => $other,
            'items' => [['product_ref' => $this->product->id, 'sku' => 'AM-NS60', 'description' => 'Amaron NS60', 'quantity' => 1, 'unit_price' => 250, 'discount' => 0]]];

        // Another branch is sent, on a new draft and on an edit: it stays the cashier's own branch, also in the number.
        $signIn('ali@test.my');
        Livewire::test(ManageInvoices::class)->callAction('create', $form)->assertHasNoActionErrors();
        $draft = Invoice::sole();
        $this->assertSame($this->branch, $draft->location_ref);
        $this->assertStringStartsWith(Invoice::numberPrefix($this->branch).'-', $draft->invoice_number);
        Livewire::test(ManageInvoices::class)->callAction(TestAction::make('edit')->table($draft), ['location_ref' => $other])->assertHasNoActionErrors();
        $this->assertSame($this->branch, $draft->fresh()->location_ref);

        // A cashier without a branch cannot sell.
        $signIn('nobranch@test.my');
        Livewire::test(ManageInvoices::class)->callAction('create', $form);
        Livewire::test(NewSale::class)->assertSee('Your account has no branch yet')->set('data.location_ref', $other)->set('data.walk_in', true)
            ->set('data.items', $form['items'])->set('data.method', 'cash')->call('complete');
        $this->assertSame(1, Invoice::count());

        // A manager still chooses the branch.
        $this->login('sales');
        Livewire::test(ManageInvoices::class)->callAction('create', $form)->assertHasNoActionErrors();
        $this->assertSame(1, Invoice::where('location_ref', $other)->count());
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
        // Every list a system asks another for has an address that works over the network.
        preg_match_all("/'([a-z]+):(feed\.[^']+)'/", file_get_contents(app_path('Link/LinkApi.php')), $feeds, PREG_SET_ORDER);
        $this->assertGreaterThan(8, count($feeds));
        foreach ($feeds as [, $system, $action]) {
            $this->withToken('test-token')->postJson("/link/$system/$action")->assertOk()->assertJsonStructure(['records']);
        }
        $this->withToken('test-token')->postJson('/link/sales/summary')->assertOk()->assertJsonStructure(['metrics', 'waiting_events']);
    }

    public function test_dashboards_show_link_status_and_all_systems(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('hq'));
        Livewire::test(SystemsOverview::class)->assertSee('Inventory')->assertSee('Stock value')->assertDontSee('offline');
        $this->login('sales');
        Livewire::test(LinkStatus::class)->assertSee('locations')->assertSee('products')
            ->call('syncNow')->assertNotified('Checked');
    }
}
