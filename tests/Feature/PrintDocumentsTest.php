<?php

namespace Tests\Feature;

use App\Models\Logins;
use App\Systems\Accounting\Filament\Resources\SupplierBills\Pages\ManageSupplierBills;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Inventory\Actions\Deliveries;
use App\Systems\Inventory\Actions\StockLedger;
use App\Systems\Inventory\Models\IncomingOrder;
use App\Systems\Inventory\Models\Product;
use App\Systems\Procurement\Actions\PurchaseOrders;
use App\Systems\Procurement\Actions\SupplierPrices;
use App\Systems\Procurement\Filament\Resources\PurchaseOrders\Pages\ManagePurchaseOrders;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\Supplier;
use App\Systems\Sales\Actions\Invoices;
use App\Systems\Sales\Filament\Resources\Invoices\Pages\ManageInvoices;
use App\Systems\Sales\Models\Customer;
use App\Systems\Sales\Models\Invoice;
use App\Systems\Sales\Models\Warranty;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** The View window shows invoices and purchase orders as paper documents, with a print page. */
class PrintDocumentsTest extends TestCase
{
    private Invoice $invoice;

    private PurchaseOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        Logins\HqUser::create(['name' => 'Aina', 'email' => 'aina@test.my', 'password' => 'secret123', 'role' => 'admin']);
        $this->syncAll();
        $product = Product::where('sku', 'AM-NS60')->firstOrFail();

        $branch = DB::connection('hq')->table('locations')->where('location_type', 'branch')->orderBy('code')->value('id');
        $this->invoice = Invoice::create(['invoice_number' => 'INV-1', 'customer_id' => Customer::create(['name' => 'Ali', 'phone' => '012-3456789'])->id,
            'location_ref' => $branch, 'status' => 'draft']);
        $this->invoice->items()->create(['product_ref' => $product->id, 'sku' => 'AM-NS60', 'description' => 'Amaron NS60', 'quantity' => 2,
            'unit_price' => 250, 'net_amount' => 0]);
        StockLedger::move($branch, $product->id, 'adjustment', 2);
        Invoices::issue($this->invoice);

        $supplier = Supplier::create(['name' => 'Amaron Malaysia', 'phone' => '03-1234567', 'payment_terms_days' => 30]);
        SupplierPrices::set($supplier, $product->id, 200);
        $warehouse = DB::connection('hq')->table('locations')->where('location_type', 'warehouse')->value('id');
        $this->order = PurchaseOrder::create(['po_number' => 'PO-77', 'supplier_id' => $supplier->id, 'location_ref' => $warehouse, 'status' => 'draft']);
        $this->order->lines()->create(['product_ref' => $product->id, 'ordered_qty' => 5, 'unit_cost' => 0]);
        PurchaseOrders::markOrdered($this->order);
    }

    private function login(string $system): void
    {
        Filament::setCurrentPanel(Filament::getPanel($system));
        $this->actingAs($this->person($system, 'aina@test.my'), $system);
    }

    public function test_invoice_view_and_print_look_like_an_invoice(): void
    {
        $this->login('sales');
        Livewire::test(ManageInvoices::class)->mountAction(TestAction::make('view')->table($this->invoice))
            ->assertMountedActionModalSee(['INV-1', 'Bill to', 'Ali', 'Amaron NS60', 'Balance due', 'RM 500.00', 'Unpaid', 'Print']);

        $this->get(route('documents.print', ['system' => 'sales', 'type' => 'invoice', 'id' => $this->invoice->id]))
            ->assertOk()->assertSee(['Print / Save as PDF', 'INV-1', '012-3456789', 'RM 500.00'])->assertDontSee('class="ab-print"', false);
    }

    public function test_invoice_shows_the_warranty_and_its_terms(): void
    {
        $this->travelTo('2026-12-31 10:00');
        $product = Product::where('sku', 'AM-NS60')->firstOrFail();
        $plan = Warranty::create(['name' => 'Six months', 'battery_brand' => 'Amaron', 'duration_months' => 6, 'max_mileage_km' => 25000, 'active' => true,
            'terms' => '6 months or 25,000 km, whichever comes first.']);
        $invoice = Invoice::create(['invoice_number' => 'INV-W', 'customer_id' => $this->invoice->customer_id, 'location_ref' => $this->invoice->location_ref, 'status' => 'draft']);
        $invoice->items()->create(['product_ref' => $product->id, 'sku' => 'AM-NS60', 'description' => 'Amaron NS60', 'quantity' => 1,
            'unit_price' => 250, 'net_amount' => 0, 'warranty_id' => $plan->id]);
        StockLedger::move($invoice->location_ref, $product->id, 'adjustment', 1);
        Invoices::issue($invoice);
        $this->login('sales');
        // Six months from 31 December is 30 June, not 1 July.
        $this->get(route('documents.print', ['system' => 'sales', 'type' => 'invoice', 'id' => $invoice->id]))
            ->assertOk()->assertSee(['Six months', '6 months or 25,000 km, whichever comes first', 'valid until 30 Jun 2027']);
    }

    public function test_purchase_order_view_and_print_look_like_an_order(): void
    {
        $this->login('procurement');
        Livewire::test(ManagePurchaseOrders::class)->mountAction(TestAction::make('view')->table($this->order))
            ->assertMountedActionModalSee(['Purchase order', 'PO-77', 'Amaron Malaysia', 'Deliver to', 'Received (good)', 'RM 1,000.00', '30 days', 'Approved by']);

        $this->get(route('documents.print', ['system' => 'procurement', 'type' => 'purchase-order', 'id' => $this->order->id]))
            ->assertOk()->assertSee(['PO-77', '03-1234567']);
    }

    public function test_supplier_bill_shows_the_defective_units_that_are_not_charged(): void
    {
        Deliveries::receive(IncomingOrder::find($this->order->id), 'DO-555', [$this->order->lines()->sole()->id => ['good' => 4, 'defective' => 1, 'reason' => 'Dead cell']], 'Ali');
        $bill = SupplierBill::withoutGlobalScopes()->sole();

        $this->login('accounting');
        Livewire::test(ManageSupplierBills::class)->mountAction(TestAction::make('view')->table($bill))
            ->assertMountedActionModalSee(['Supplier bill', 'DO-555', 'GRN-', 'Good units · to pay', 'Defective units · not charged', 'A replacement comes with its own bill.',
                'Dead cell', 'RM 1,000.00', 'RM 800.00', 'RM 200.00', 'Balance due']);
        $this->get(route('documents.print', ['system' => 'accounting', 'type' => 'supplier-bill', 'id' => $bill->id]))
            ->assertOk()->assertSee(['DO-555', 'Approved for payment by']);

        // Procurement off: the bill is Accounting's own and can still be paid; only what Procurement owns is missing.
        config(['autobattery.pretend_offline' => ['procurement', 'inventory']]);
        Livewire::test(ManageSupplierBills::class)->assertSee('Procurement is offline')->assertActionVisible(TestAction::make('pay')->table($bill))
            ->mountAction(TestAction::make('view')->table($bill))
            ->assertMountedActionModalSee(['DO-555', 'RM 800.00', 'Inventory is offline, so the batteries cannot be shown now']);
    }

    public function test_print_page_needs_a_sign_in_to_the_right_system(): void
    {
        $this->get(route('documents.print', ['system' => 'sales', 'type' => 'invoice', 'id' => $this->invoice->id]))->assertForbidden();
        $this->login('procurement');
        $this->get(route('documents.print', ['system' => 'sales', 'type' => 'invoice', 'id' => $this->invoice->id]))->assertForbidden();
        $this->get(route('documents.print', ['system' => 'procurement', 'type' => 'invoice', 'id' => $this->invoice->id]))->assertNotFound();
        $this->get(route('documents.print', ['system' => 'sales', 'type' => 'receipt', 'id' => $this->invoice->id]))->assertNotFound();
    }
}
