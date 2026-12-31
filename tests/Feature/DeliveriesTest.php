<?php

namespace Tests\Feature;

use App\Link\LinkApi;
use App\Link\Outbox;
use App\Link\Refs;
use App\Link\Summary;
use App\Link\Sync;
use App\Link\Tables;
use App\Models\Logins;
use App\Systems\Accounting\Actions\Bills;
use App\Systems\Accounting\Filament\Resources\SupplierBills\Pages\ManageSupplierBills;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Inventory\Actions\Deliveries;
use App\Systems\Inventory\Filament\Resources\IncomingOrders\Pages\ManageIncomingOrders;
use App\Systems\Inventory\Models\Delivery;
use App\Systems\Inventory\Models\IncomingOrder;
use App\Systems\Inventory\Models\Product;
use App\Systems\Inventory\Models\StockBalance;
use App\Systems\Procurement\Actions\PurchaseOrders;
use App\Systems\Procurement\Actions\SupplierPrices;
use App\Systems\Procurement\Filament\Resources\Defects\Pages\ListDefects;
use App\Systems\Procurement\Filament\Resources\PurchaseOrders\Pages\ManagePurchaseOrders;
use App\Systems\Procurement\Filament\Resources\Suppliers\Pages\ManageSuppliers;
use App\Systems\Procurement\Models\DeliveredLine;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\Receipt;
use App\Systems\Procurement\Models\Supplier;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** Ordered in Procurement → received in Inventory (good and defective) → GRN in Procurement → bills in Accounting. */
class DeliveriesTest extends TestCase
{
    private const WAREHOUSE = '84c14b20-2699-5bb1-beb4-fca8c0c3d344';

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
        $this->actingAs($model::byEmail('aina@test.my'), $system);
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
                $a => ['arrived' => 10, 'defective' => 2, 'reason' => 'Dead cell'], $b => ['arrived' => 4, 'defective' => 0, 'reason' => null],
            ]])->assertHasNoActionErrors();

        // Only good units are in stock, at the order's cost.
        $this->assertSame(8, $this->onHand($this->a));
        $this->assertSame(4, $this->onHand($this->b));
        $this->assertEquals(200, (float) StockBalance::where(['location_ref' => self::WAREHOUSE, 'product_id' => $this->a->id])->value('avg_cost'));
        $this->assertSame(2, IncomingOrder::with('lines')->find($po->id)->outstanding());

        // Procurement: GRN with its lines; the 2 defective are still owed.
        $receipt = Receipt::sole();
        $this->assertSame(['2200.00', '400.00', 'DO-100', 'Aina'], [$receipt->total_cost, $receipt->defective_cost, $receipt->supplier_document, $receipt->received_by_name]);
        $lineA = $receipt->delivered()->firstWhere('sku', 'AM-NS60');
        $this->assertSame([8, 2, 'Dead cell', 'waiting'], [$lineA->good_qty, $lineA->defective_qty, $lineA->defect_reason, $lineA->replacement]);
        $po->refresh();
        $this->assertSame('partially_received', $po->status);
        $this->assertSame(8, $po->lines()->find($a)->received_qty);

        // Accounting: one bill, for the good units; the defective ones are not charged.
        $goods = SupplierBill::withoutGlobalScopes()->sole();
        $this->assertSame(['DO-100', '2200.00', 'unpaid', $receipt->id], [$goods->bill_number, $goods->amount, $goods->status, $goods->receipt_ref]);
        $this->assertSame(today()->addDays(30)->toDateString(), $goods->due_date->toDateString());
        // What is owed counts only the goods bill.
        $owed = collect(Summary::for('accounting')['metrics'])->firstWhere('label', 'Unpaid supplier bills')['value'];
        $this->assertEquals(2200, $owed);

        // Accounting screen: a defect record from an earlier version is not listed; the bill keeps its supplier, number and amount.
        $old = SupplierBill::create(['supplier_ref' => $goods->supplier_ref, 'receipt_ref' => $receipt->id, 'kind' => 'defects', 'bill_number' => 'DO-100-DEF',
            'amount' => 400, 'paid_amount' => 0, 'status' => 'record', 'bill_date' => today(), 'due_date' => today()]);
        $this->login('accounting');
        Livewire::test(ManageSupplierBills::class)->assertCanSeeTableRecords([$goods])->assertCanNotSeeTableRecords([$old])->assertCountTableRecords(1)
            ->assertActionVisible(TestAction::make('pay')->table($goods));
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
        $this->assertSame(2, SupplierBill::count());
        $this->assertSame('400.00', SupplierBill::where('bill_number', 'DO-101')->value('amount'));

        // Screens show the deliveries with good and defective units.
        $this->login('procurement');
        Livewire::test(ManagePurchaseOrders::class)->mountAction(TestAction::make('view')->table($po))->assertMountedActionModalSee(['Received (good)', 'GRN-', 'DO-100', 'Dead cell']);
        $this->login('inventory');
        Livewire::test(ManageIncomingOrders::class)->set('activeTab', 'received')
            ->mountAction(TestAction::make('view')->table(IncomingOrder::find($po->id)))->assertMountedActionModalSee(['DO-100', 'Dead cell', 'Still to come']);

        // Live table of GRN lines, for Inventory and Accounting.
        $this->assertArrayHasKey('inventory.delivery_lines', Tables::offeredTo('accounting'));
        $page = Tables::page('inventory', 'delivery_lines', 'Dead');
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
        $this->assertSame(1, SupplierBill::withoutGlobalScopes()->count());
    }

    public function test_events_wait_while_inventory_and_accounting_are_offline(): void
    {
        DB::connection('procurement')->table('link_outbox')->delete(); // the costs set above
        $online = ['hq', 'procurement', 'inventory', 'sales', 'accounting'];
        config(['autobattery.systems' => ['hq', 'procurement', 'sales'], 'autobattery.urls.inventory' => 'http://127.0.0.1:9', 'autobattery.urls.accounting' => 'http://127.0.0.1:9']);
        $po = $this->order();
        $this->assertSame('ordered', $po->status, 'ordering is not blocked');
        $this->assertSame(1, Outbox::waiting('procurement'));

        // Inventory is back: it reads the order and receives it; Accounting is still off.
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
        $this->actingAs(Logins\InventoryUser::byEmail('ali@test.my'), 'inventory');
        Livewire::test(ManageIncomingOrders::class)->assertCanNotSeeTableRecords([$order]);
        $this->actingAs(Logins\InventoryUser::byEmail('faizal@test.my'), 'inventory');
        Livewire::test(ManageIncomingOrders::class)->assertCanSeeTableRecords([$order]);
    }

    public function test_cancelled_order_leaves_inventory(): void
    {
        $po = $this->order();
        PurchaseOrders::cancel($po);
        $this->assertSame('closed', IncomingOrder::find($po->id)->status);
    }

    public function test_receive_form_works_out_good_units_and_waits_for_right_numbers(): void
    {
        $po = $this->order();
        $a = $this->lineOf($po, $this->a);
        $this->login('inventory');
        $form = Livewire::test(ManageIncomingOrders::class)->mountAction(TestAction::make('receive')->table(IncomingOrder::find($po->id)));
        $set = fn (string $field, $value) => $form->set("mountedActions.0.data.$field", $value);
        $submitOff = fn () => $form->instance()->getMountedAction()->getModalSubmitAction()->isDisabled();

        // The document number is filled in, so a delivery without problems needs no typing.
        $this->assertSame('DO-1', $form->get('mountedActions.0.data.supplier_document'));
        $this->assertFalse($submitOff());
        $set('supplier_document', '')->assertMountedActionModalSee('Enter the supplier delivery order or invoice number.');
        $this->assertTrue($submitOff());
        $set('supplier_document', 'DO-1');

        $all = (int) $form->get("mountedActions.0.data.lines.$a.arrived");
        $set("lines.$a.defective", 1)->assertMountedActionModalSee('give the defect reason.')->assertMountedActionModalSee((string) ($all - 1));
        $this->assertTrue($submitOff());
        $set("lines.$a.defective", $all + 1)->assertMountedActionModalSee('is more than the');
        $this->assertTrue($submitOff());
        $set("lines.$a.defective", 1);
        $set("lines.$a.arrived", $all + 1)->assertMountedActionModalSee("only $all still to come.");
        $this->assertTrue($submitOff());

        $set("lines.$a.arrived", $all);
        $set("lines.$a.reason", 'Dead cell');
        $this->assertFalse($submitOff());
        // "Other" needs its own words, and those are what is kept.
        $set("lines.$a.reason", 'other')->assertMountedActionModalSee('give the defect reason.');
        $this->assertTrue($submitOff());
        $set("lines.$a.other_reason", 'Wet box');
        $this->assertFalse($submitOff());
        $form->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame($all - 1, IncomingOrder::find($po->id)->lines()->find($a)->received_qty);

        $this->assertSame('Wet box', IncomingOrder::find($po->id)->deliveries()->sole()->lines()->where('defective_qty', 1)->sole()->defect_reason);

        // The bill has the same number; the replacement delivery gets the next one.
        $this->assertSame(['DO-1'], SupplierBill::withoutGlobalScopes()->pluck('bill_number')->all());
        $this->assertSame('DO-1-2', IncomingOrder::find($po->id)->nextDocument());
    }

    public function test_defects_list_follows_replacements_by_itself(): void
    {
        $po = $this->order();
        [$a, $b] = [$this->lineOf($po, $this->a), $this->lineOf($po, $this->b)];
        $receive = function (string $doc, array $lines) use ($po) {
            $this->travel(1)->hours();
            Deliveries::receive(IncomingOrder::find($po->id), $doc, $lines, 'Ali');
        };
        $defect = fn (string $doc, string $line) => DeliveredLine::where('purchase_order_line_id', $line)->where('receipt_id', strtolower(Receipt::where('supplier_document', $doc)->value('id')))->sole();
        // The status shown and the tab that lists it always agree.
        $check = function (array $expected) use ($defect) {
            foreach ($expected as [$doc, $line, $status]) {
                $record = $defect($doc, $line);
                $this->assertSame($status, $record->replacement, $doc);
                foreach (array_keys(DeliveredLine::REPLACEMENT) as $tab) {
                    $this->assertSame($tab === $status, DeliveredLine::where('replacement', $tab)->whereKey($record->id)->exists(), "$doc in $tab");
                }
            }
        };

        // 10 ordered: 8 good, 2 defective to be replaced. 4 ordered: 3 good, 1 defective, no replacement.
        $receive('D1', [$a => ['good' => 8, 'defective' => 2, 'reason' => 'Dead cell'], $b => ['good' => 3, 'defective' => 1, 'reason' => 'Leaking', 'replace' => false]]);
        $check([['D1', $a, 'waiting'], ['D1', $b, 'none']]);
        $this->assertSame([2, 0], [IncomingOrder::find($po->id)->outstanding(), IncomingOrder::find($po->id)->lines()->find($b)->outstanding()]);

        // One of the two replacements is defective too: the first defect is settled, the new one waits.
        $receive('D2', [$a => ['good' => 1, 'defective' => 1, 'reason' => 'Leaking']]);
        $check([['D1', $a, 'replaced'], ['D2', $a, 'waiting'], ['D1', $b, 'none']]);

        $this->login('procurement');
        Livewire::test(ListDefects::class)->assertSet('activeTab', 'waiting')->assertCanSeeTableRecords([$defect('D2', $a)])->assertCountTableRecords(1)
            ->set('activeTab', 'all')->assertCountTableRecords(3)->searchTable('AM-NS60')->assertCountTableRecords(2)
            ->searchTable('PO-1')->assertCountTableRecords(3)->filterTable('supplier_id', $this->supplier->id)->assertCountTableRecords(3);
        Livewire::test(ManageSuppliers::class)->assertSee('1 waiting');

        $receive('D3', [$a => ['good' => 1]]);
        $check([['D1', $a, 'replaced'], ['D2', $a, 'replaced'], ['D1', $b, 'none']]);
        // 13 of 14 came and nothing more is waited for: finished on both sides.
        $this->assertSame(['received', 'received'], [$po->fresh()->status, IncomingOrder::find($po->id)->status]);
        $this->assertSame(3, $this->onHand($this->b));
    }

    public function test_no_replacement_is_chosen_when_receiving_and_told_to_procurement(): void
    {
        $po = $this->order(10, 4);
        [$a, $b] = [$this->lineOf($po, $this->a), $this->lineOf($po, $this->b)];
        $this->login('inventory');
        Livewire::test(ManageIncomingOrders::class)->callAction(TestAction::make('receive')->table(IncomingOrder::find($po->id)), ['lines' => [
            $a => ['arrived' => 10, 'defective' => 1, 'reason' => 'Dead cell', 'replacement' => 'no'], $b => ['arrived' => 4, 'defective' => 0]]])->assertHasNoActionErrors();
        $this->assertSame('received', $po->fresh()->status);
        $message = Logins\ProcurementUser::byEmail('aina@test.my')->notifications()->get()->firstWhere(fn ($n) => str_contains($n->data['title'], 'defective'))->data;
        $this->assertStringContainsString('No replacement for 1: order again if still needed', $message['body']);
        $this->assertStringContainsString('/procurement/defects?', $message['actions'][0]['url']);

        // Procurement closing an order ends the waiting too.
        $po = PurchaseOrder::create(['po_number' => 'PO-2', 'supplier_id' => $this->supplier->id, 'location_ref' => self::WAREHOUSE, 'status' => 'draft']);
        $line = $po->lines()->create(['product_ref' => $this->a->id, 'ordered_qty' => 2, 'unit_cost' => 0]);
        PurchaseOrders::markOrdered($po);
        Deliveries::receive(IncomingOrder::find($po->id), 'D9', [$line->id => ['good' => 1, 'defective' => 1, 'reason' => 'Leaking']], 'Ali');
        $this->assertSame(1, DeliveredLine::where('replacement', 'waiting')->count());
        PurchaseOrders::close($po->fresh(), 'Supplier has none left');
        $this->assertSame('none', DeliveredLine::where('purchase_order_line_id', $line->id)->sole()->replacement);
        $this->assertSame(2, DeliveredLine::where('replacement', 'none')->count());
    }

    public function test_orders_and_deliveries_are_kept_once(): void
    {
        $this->assertSame([], array_filter(['incoming_orders', 'incoming_order_lines'], fn ($t) => DB::connection('inventory')->getSchemaBuilder()->hasTable($t)));
        $this->assertFalse(DB::connection('procurement')->getSchemaBuilder()->hasTable('receipt_lines'));
        $this->assertTrue(DB::connection('procurement')->getSchemaBuilder()->hasTable('receipts'));
    }

    /** Inventory counted a delivery and its message has not reached Procurement: Procurement still says nothing came. */
    public function test_the_same_units_cannot_be_received_twice_while_the_message_waits(): void
    {
        $po = $this->order(10, 4);
        [$a, $b] = [$this->lineOf($po, $this->a), $this->lineOf($po, $this->b)];
        $delivery = Delivery::create(['purchase_order_ref' => $po->id, 'location_ref' => self::WAREHOUSE, 'supplier_document' => 'D1', 'received_at' => now(), 'received_by' => 'Ali']);
        $delivery->lines()->create(['purchase_order_line_ref' => $a, 'product_id' => $this->a->id, 'good_qty' => 10, 'defective_qty' => 0, 'unit_cost' => 200, 'will_replace' => true]);
        $this->assertSame(0, $po->lines()->find($a)->received_qty, 'Procurement does not know yet');

        $order = IncomingOrder::with('lines')->find($po->id);
        $this->assertSame([0, 4], [$order->lines->find($a)->outstanding(), $order->lines->find($b)->outstanding()]);
        $this->assertThrows(fn () => Deliveries::receive($order, 'D2', [$a => ['good' => 10]], 'Ali'), ValidationException::class);
        $delivery->lines()->create(['purchase_order_line_ref' => $b, 'product_id' => $this->b->id, 'good_qty' => 4, 'defective_qty' => 0, 'unit_cost' => 150, 'will_replace' => true]);
        $this->assertSame('received', IncomingOrder::find($po->id)->status);
        $this->assertSame(1, Delivery::count());
    }

    /** The page was opened before Procurement ended the order, or before someone else received it. */
    public function test_procurement_is_asked_again_when_receiving(): void
    {
        $po = $this->order(10, 4);
        [$a, $b] = [$this->lineOf($po, $this->a), $this->lineOf($po, $this->b)];
        $opened = IncomingOrder::with('lines')->find($po->id);
        Deliveries::receive($opened, 'D1', [$a => ['good' => 10]], 'Ali');
        $this->assertThrows(fn () => Deliveries::receive($opened, 'D2', [$a => ['good' => 10]], 'Faizal'), ValidationException::class);
        PurchaseOrders::close($po->fresh(), 'No more');
        $this->assertThrows(fn () => Deliveries::receive($opened, 'D3', [$b => ['good' => 4]], 'Faizal'), ValidationException::class, 'This order is closed.');
        $this->assertSame([1, 10, 0], [Delivery::count(), $this->onHand($this->a), $this->onHand($this->b)]);
    }

    public function test_one_system_off(): void
    {
        $po = $this->order();
        $a = $this->lineOf($po, $this->a);
        $opened = IncomingOrder::with('lines')->find($po->id);
        Deliveries::receive($opened, 'D1', [$a => ['good' => 8, 'defective' => 2, 'reason' => 'Leaking']], 'Ali');

        // Procurement off: nothing can be received, and nothing is half saved.
        config(['autobattery.pretend_offline' => ['procurement']]);
        $this->login('inventory');
        Livewire::test(ManageIncomingOrders::class)->assertSee('Procurement is offline')->assertCountTableRecords(0);
        $this->assertThrows(fn () => Deliveries::receive($opened, 'D2', [$a => ['good' => 2]], 'Ali'), ValidationException::class);
        $this->assertSame([1, 8], [Delivery::count(), $this->onHand($this->a)]);

        // Inventory off: Procurement still has its orders and GRN, without what was inside.
        config(['autobattery.pretend_offline' => ['inventory']]);
        $this->login('procurement');
        Livewire::test(ListDefects::class)->assertSee('Inventory is offline')->assertCountTableRecords(0);
        Livewire::test(ManageSuppliers::class)->assertSee('Inventory is offline');
        Livewire::test(ManagePurchaseOrders::class)->mountAction(TestAction::make('view')->table($po))->assertMountedActionModalSee(['GRN-', 'D1', 'Inventory is offline']);

        // Both on again: everything shows, nothing had to be brought up to date.
        config(['autobattery.pretend_offline' => []]);
        Livewire::test(ListDefects::class)->assertCountTableRecords(1);
        Deliveries::receive($opened, 'D2', [$a => ['good' => 2]], 'Ali');
        $this->assertSame('partially_received', $po->fresh()->status);
    }

    /** Computers with one worker: answering must not need anyone else. */
    public function test_order_and_delivery_answers_ask_nobody(): void
    {
        $po = $this->order();
        Deliveries::receive(IncomingOrder::find($po->id), 'D1', [$this->lineOf($po, $this->a) => ['good' => 9, 'defective' => 1, 'reason' => 'Leaking']], 'Ali');
        $id = Receipt::sole()->id;
        Http::fake();
        foreach ([['procurement', 'feed.orders', []], ['procurement', 'feed.receipts', ['ids' => [$id]]], ['inventory', 'feed.defects', []], ['inventory', 'feed.deliveries', ['ids' => [$id]]],
            ['inventory', 'table', ['name' => 'delivery_lines']], ['procurement', 'table', ['name' => 'purchase_orders']]] as [$system, $action, $data]) {
            config(['autobattery.systems' => [$system], 'autobattery.urls' => array_fill_keys(['hq', 'procurement', 'inventory', 'sales', 'accounting'], 'http://other.test')]);
            Refs::forget();
            $this->assertNotEmpty(LinkApi::handle($system, $action, $data));
        }
        Http::assertNothingSent();
    }

    /** SQL Server gives ids in capitals; what comes over the link has small letters. */
    public function test_ids_match_whatever_their_capitals(): void
    {
        $po = $this->order();
        PurchaseOrders::recordDelivery(['delivery_id' => '0f9d1c2e-1111-4a5b-9c8d-000000000001', 'po_id' => $po->id, 'supplier_document' => 'D1', 'received_at' => now()->toDateTimeString(),
            'lines' => [['line_id' => strtoupper($this->lineOf($po, $this->a)), 'product_id' => $this->a->id, 'good_qty' => 9, 'defective_qty' => 1, 'defect_reason' => 'Leaking', 'unit_cost' => '200.00']]]);
        $this->assertSame(9, $po->lines()->find($this->lineOf($po, $this->a))->received_qty);
        $this->assertSame('AM-NS60', Refs::get('procurement', 'product', strtoupper($this->a->id))?->code);
    }

    public function test_delivery_with_only_defective_units_gives_accounting_nothing_to_pay(): void
    {
        $po = $this->order();
        $a = $this->lineOf($po, $this->a);
        Deliveries::receive(IncomingOrder::find($po->id), 'D1', [$a => ['good' => 0, 'defective' => 1, 'reason' => 'Leaking']], 'Ali');
        $this->assertSame([1, 0], [Receipt::count(), SupplierBill::withoutGlobalScopes()->count()]);
        // The replacement arrives later: now there is a bill, for that one battery.
        Deliveries::receive(IncomingOrder::find($po->id), 'D2', [$a => ['good' => 1]], 'Ali');
        $this->assertSame(['D2'], SupplierBill::pluck('bill_number')->all());
    }
}
