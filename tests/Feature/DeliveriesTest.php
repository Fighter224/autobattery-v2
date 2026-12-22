<?php

namespace Tests\Feature;

use App\Link\LinkApi;
use App\Link\Outbox;
use App\Link\Summary;
use App\Link\Sync;
use App\Link\Tables;
use App\Models\Logins;
use App\Systems\Accounting\Actions\Bills;
use App\Systems\Accounting\Filament\Resources\SupplierBills\Pages\ManageSupplierBills;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Inventory\Actions\Deliveries;
use App\Systems\Inventory\Filament\Resources\IncomingOrders\Pages\ManageIncomingOrders;
use App\Systems\Inventory\Models\IncomingOrder;
use App\Systems\Inventory\Models\Product;
use App\Systems\Inventory\Models\StockBalance;
use App\Systems\Procurement\Actions\PurchaseOrders;
use App\Systems\Procurement\Actions\SupplierPrices;
use App\Systems\Procurement\Filament\Resources\PurchaseOrders\Pages\ManagePurchaseOrders;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\Receipt;
use App\Systems\Procurement\Models\Supplier;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** Ordered in Procurement → received in Inventory (good and defective) → GRN in Procurement → bills in Accounting. */
class DeliveriesTest extends TestCase
{
    private const WAREHOUSE = 'c17edd88-9e88-5cf5-b79d-02f0293a2ad4';

    private Supplier $supplier;

    private Product $a;

    private Product $b;

    protected function setUp(): void
    {
        parent::setUp();
        Logins\HqUser::create(['name' => 'Aina', 'email' => 'aina@test.my', 'password' => 'secret123', 'role' => 'admin']);
        $this->syncAll();
        $this->a = Product::where('sku', 'AM-NS60')->firstOrFail();
        $this->b = Product::where('brand', 'Amaron')->where('id', '!=', $this->a->id)->orderBy('sku')->firstOrFail();
        $this->supplier = Supplier::create(['name' => 'Amaron Malaysia', 'payment_terms_days' => 30]);
        SupplierPrices::set($this->supplier, $this->a->id, 200);
        SupplierPrices::set($this->supplier, $this->b->id, 150);
    }

    private function order(int $qtyA = 10, int $qtyB = 4): PurchaseOrder
    {
        $po = PurchaseOrder::create(['po_number' => 'PO-1', 'supplier_id' => $this->supplier->id, 'location_ref' => self::WAREHOUSE,
            'status' => 'draft', 'expected_at' => today()->addDays(3)]);
        $po->lines()->create(['product_ref' => $this->a->id, 'ordered_qty' => $qtyA, 'unit_cost' => 0]);
        $po->lines()->create(['product_ref' => $this->b->id, 'ordered_qty' => $qtyB, 'unit_cost' => 0]);
        PurchaseOrders::markOrdered($po);

        return $po->fresh('lines');
    }

    private function lineOf(PurchaseOrder $po, Product $p): string
    {
        return $po->lines->firstWhere('product_ref', $p->id)->id;
    }

    private function onHand(Product $p): int
    {
        return (int) StockBalance::where(['location_ref' => self::WAREHOUSE, 'product_id' => $p->id])->value('on_hand');
    }

    private function login(string $system): void
    {
        Filament::setCurrentPanel(Filament::getPanel($system));
        $model = ['procurement' => Logins\ProcurementUser::class, 'inventory' => Logins\InventoryUser::class, 'accounting' => Logins\AccountingUser::class][$system];
        $this->actingAs($model::where('email', 'aina@test.my')->firstOrFail(), $system);
    }

    public function test_delivery_with_defects_then_replacement(): void
    {
        $po = $this->order();
        $a = $this->lineOf($po, $this->a);
        $b = $this->lineOf($po, $this->b);

        // Inventory sees the order at the warehouse.
        $incoming = IncomingOrder::with('lines')->findOrFail($po->id);
        $this->assertSame(['open', 14], [$incoming->status, $incoming->outstanding()]);

        // 10 + 4 arrive: 2 of A are defective.
        $this->login('inventory');
        Livewire::test(ManageIncomingOrders::class)->assertCanSeeTableRecords([$incoming])
            ->callAction(TestAction::make('receive')->table($incoming), ['supplier_document' => 'DO-100', 'lines' => [
                $a => ['good' => 8, 'defective' => 2, 'reason' => 'Dead cell'], $b => ['good' => 4, 'defective' => 0, 'reason' => null],
            ]])->assertHasNoActionErrors();

        // Only good units are in stock, at the order's cost.
        $this->assertSame(8, $this->onHand($this->a));
        $this->assertSame(4, $this->onHand($this->b));
        $this->assertEquals(200, (float) StockBalance::where(['location_ref' => self::WAREHOUSE, 'product_id' => $this->a->id])->value('avg_cost'));
        $this->assertSame(2, IncomingOrder::with('lines')->find($po->id)->outstanding());

        // Procurement: GRN with its lines; the 2 defective are still owed.
        $receipt = Receipt::with('lines')->sole();
        $this->assertSame(['2200.00', '400.00', 'DO-100', 'Aina'], [$receipt->total_cost, $receipt->defective_cost, $receipt->supplier_document, $receipt->received_by_name]);
        $lineA = $receipt->lines->firstWhere('purchase_order_line_id', $a);
        $this->assertSame([8, 2, 'Dead cell'], [$lineA->good_qty, $lineA->defective_qty, $lineA->defect_reason]);
        $po->refresh();
        $this->assertSame('partially_received', $po->status);
        $this->assertSame(8, $po->lines()->find($a)->received_qty);

        // Accounting: a goods bill to pay and a defect bill kept as a record.
        $goods = SupplierBill::where('kind', 'goods')->sole();
        $defects = SupplierBill::where('kind', 'defects')->sole();
        $this->assertSame(['DO-100', '2200.00', 'unpaid', $receipt->id], [$goods->bill_number, $goods->amount, $goods->status, $goods->receipt_ref]);
        $this->assertSame(today()->addDays(30)->toDateString(), $goods->due_date->toDateString());
        $this->assertSame(['DO-100-DEF', '400.00', 'record'], [$defects->bill_number, $defects->amount, $defects->status]);
        // What is owed counts only the goods bill.
        $owed = collect(Summary::for('accounting')['metrics'])->firstWhere('label', 'Unpaid supplier bills')['value'];
        $this->assertEquals(2200, $owed);
        $this->assertThrows(fn () => Bills::pay($defects, 400, 'transfer', null, today()->toDateString(), null), ValidationException::class);

        // Accounting screen: the defect record cannot be paid or edited; the goods bill keeps its supplier, number and amount.
        $this->login('accounting');
        Livewire::test(ManageSupplierBills::class)->assertCanSeeTableRecords([$goods, $defects])
            ->assertActionHidden(TestAction::make('pay')->table($defects))
            ->assertActionVisible(TestAction::make('pay')->table($goods))
            ->filterTable('kind', 'defects')->assertCanSeeTableRecords([$defects])->assertCanNotSeeTableRecords([$goods]);
        Livewire::test(ManageSupplierBills::class)
            ->callAction(TestAction::make('edit')->table($goods), ['bill_number' => 'CHANGED', 'amount' => 1, 'bill_date' => today()->toDateString(), 'due_date' => today()->addDays(40)->toDateString()])
            ->assertHasNoActionErrors();
        $this->assertSame(['DO-100', '2200.00', today()->addDays(40)->toDateString()], [$goods->fresh()->bill_number, $goods->fresh()->amount, $goods->fresh()->due_date->toDateString()]);

        // The replacements come in a later delivery: the order is complete.
        Deliveries::receive(IncomingOrder::find($po->id), 'DO-101', [$a => ['good' => 2, 'defective' => 0]], 'Faizal');
        $this->assertSame('received', $po->fresh()->status);
        $this->assertSame('received', IncomingOrder::find($po->id)->status);
        $this->assertSame(10, $this->onHand($this->a));
        $this->assertSame(2, Receipt::count());
        $this->assertSame(3, SupplierBill::count());
        $this->assertSame('400.00', SupplierBill::where('bill_number', 'DO-101')->value('amount'));

        // Screens show the deliveries with good and defective units.
        $this->login('procurement');
        Livewire::test(ManagePurchaseOrders::class)->mountAction(TestAction::make('view')->table($po))->assertMountedActionModalSee(['Received (good)', 'GRN-', 'DO-100', 'Dead cell']);
        $this->login('inventory');
        Livewire::test(ManageIncomingOrders::class)->filterTable('status', 'received')
            ->mountAction(TestAction::make('view')->table(IncomingOrder::find($po->id)))->assertMountedActionModalSee(['DO-100', 'Dead cell', 'Still to come']);

        // Live table of GRN lines, for Inventory and Accounting.
        $this->assertArrayHasKey('procurement.receipt_lines', Tables::offeredTo('accounting'));
        $page = Tables::page('procurement', 'receipt_lines', 'Dead');
        $this->assertSame(1, $page['total']);
    }

    public function test_receiving_is_checked(): void
    {
        $po = $this->order(5, 2);
        $a = $this->lineOf($po, $this->a);
        $order = IncomingOrder::find($po->id);
        $refused = fn (array $lines, string $doc = 'DO-1') => $this->assertThrows(fn () => Deliveries::receive($order, $doc, $lines, 'Ali'), ValidationException::class);

        $refused([$a => ['good' => 5, 'defective' => 1, 'reason' => 'Leaking']]);   // more than ordered
        $refused([$a => ['good' => 1, 'defective' => 1]]);                           // no reason
        $refused([$a => ['good' => 0, 'defective' => 0]]);                           // nothing
        $refused([$a => ['good' => 1]], '  ');                                       // no supplier document
        $this->assertSame(0, DB::connection('inventory')->table('deliveries')->count());
        $this->assertSame(0, $this->onHand($this->a));
    }

    public function test_same_events_twice_change_nothing(): void
    {
        $po = $this->order();
        $a = $this->lineOf($po, $this->a);
        Deliveries::receive(IncomingOrder::find($po->id), 'DO-7', [$a => ['good' => 3, 'defective' => 1, 'reason' => 'Cracked case']], 'Ali');

        // Every event sent so far arrives a second time.
        foreach (['procurement', 'inventory'] as $from) {
            foreach (DB::connection($from)->table('link_outbox')->get() as $event) {
                LinkApi::handle($event->destination, 'event', ['event_id' => $event->event_id, 'kind' => $event->kind, 'record_id' => $event->record_id,
                    'from' => $from, 'payload' => json_decode($event->payload, true)]);
            }
        }
        $this->assertSame(1, IncomingOrder::count());
        $this->assertSame(1, Receipt::count());
        $this->assertSame(3, $po->lines()->find($a)->received_qty);
        $this->assertSame(3, IncomingOrder::find($po->id)->lines()->find($a)->received_qty);
        $this->assertSame(3, $this->onHand($this->a));
        $this->assertSame(['defects' => 1, 'goods' => 1], SupplierBill::pluck('kind')->countBy()->sortKeys()->all());
    }

    public function test_events_wait_while_inventory_and_accounting_are_offline(): void
    {
        $online = ['hq', 'procurement', 'inventory', 'sales', 'accounting'];
        config(['autobattery.systems' => ['hq', 'procurement', 'sales'], 'autobattery.urls.inventory' => 'http://127.0.0.1:9', 'autobattery.urls.accounting' => 'http://127.0.0.1:9']);
        $po = $this->order();
        $this->assertSame('ordered', $po->status, 'ordering is not blocked');
        $this->assertSame(1, Outbox::waiting('procurement'));
        $this->assertSame(0, IncomingOrder::count());

        // Inventory is back: the order arrives and is received; Accounting is still off.
        config(['autobattery.systems' => ['hq', 'procurement', 'inventory', 'sales']]);
        DB::connection('procurement')->table('link_outbox')->update(['next_attempt_at' => null]);
        Sync::run('procurement');
        Deliveries::receive(IncomingOrder::find($po->id), 'DO-9', [$this->lineOf($po, $this->a) => ['good' => 10]], 'Ali');
        $this->assertSame(1, Receipt::count());
        $this->assertSame(1, Outbox::waiting('procurement'), 'the receipt waits for Accounting');
        $this->assertSame(0, SupplierBill::count());

        config(['autobattery.systems' => $online]);
        DB::connection('procurement')->table('link_outbox')->update(['next_attempt_at' => null]);
        Sync::run('procurement');
        $this->assertSame(0, Outbox::waiting('procurement'));
        $this->assertSame('2000.00', SupplierBill::sole()->amount);

        // Procurement closes the order short: Inventory stops expecting it.
        PurchaseOrders::close($po->fresh(), 'Supplier has no more');
        $this->assertSame('closed', IncomingOrder::find($po->id)->status);
    }

    public function test_storekeeper_sees_deliveries_for_own_location(): void
    {
        $po = $this->order();
        $branch = DB::connection('hq')->table('locations')->where('location_type', 'branch')->orderBy('code')->value('id');
        foreach ([[self::WAREHOUSE, 'faizal@test.my'], [$branch, 'ali@test.my']] as [$location, $email]) {
            Logins\HqUser::create(['name' => $email, 'email' => $email, 'password' => 'secret123', 'role' => 'storekeeper', 'location_id' => $location]);
        }
        $this->syncAll();
        $order = IncomingOrder::find($po->id);
        Filament::setCurrentPanel(Filament::getPanel('inventory'));
        $this->actingAs(Logins\InventoryUser::where('email', 'ali@test.my')->firstOrFail(), 'inventory');
        Livewire::test(ManageIncomingOrders::class)->assertCanNotSeeTableRecords([$order]);
        $this->actingAs(Logins\InventoryUser::where('email', 'faizal@test.my')->firstOrFail(), 'inventory');
        Livewire::test(ManageIncomingOrders::class)->assertCanSeeTableRecords([$order]);
    }

    public function test_cancelled_order_leaves_inventory(): void
    {
        $po = $this->order();
        PurchaseOrders::cancel($po);
        $this->assertSame('closed', IncomingOrder::find($po->id)->status);
    }
}
