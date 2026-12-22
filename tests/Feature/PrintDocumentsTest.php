<?php

namespace Tests\Feature;

use App\Models\Logins;
use App\Support\Systems;
use App\Systems\Accounting\Actions\ReceiptsToBill;
use App\Systems\Accounting\Filament\Resources\SupplierBills\Pages\ManageSupplierBills;
use App\Systems\Accounting\Models\SupplierBill;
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
        $this->actingAs(Systems::loginModel($system)::where('email', 'aina@test.my')->firstOrFail(), $system);
    }

    public function test_invoice_view_and_print_look_like_an_invoice(): void
    {
        $this->login('sales');
        Livewire::test(ManageInvoices::class)->mountAction(TestAction::make('view')->table($this->invoice))
            ->assertMountedActionModalSee(['INV-1', 'Bill to', 'Ali', 'Amaron NS60', 'Balance due', 'RM 500.00', 'Unpaid', 'Print']);

        $this->get(route('documents.print', ['system' => 'sales', 'type' => 'invoice', 'id' => $this->invoice->id]))
            ->assertOk()->assertSee(['Print / Save as PDF', 'INV-1', '012-3456789', 'RM 500.00'])->assertDontSee('class="ab-print"', false);
    }

    public function test_purchase_order_view_and_print_look_like_an_order(): void
    {
        $this->login('procurement');
        Livewire::test(ManagePurchaseOrders::class)->mountAction(TestAction::make('view')->table($this->order))
            ->assertMountedActionModalSee(['Purchase order', 'PO-77', 'Amaron Malaysia', 'Deliver to', 'Received (good)', 'RM 1,000.00', '30 days', 'Approved by']);

        $this->get(route('documents.print', ['system' => 'procurement', 'type' => 'purchase-order', 'id' => $this->order->id]))
            ->assertOk()->assertSee(['PO-77', '03-1234567']);
    }

    public function test_supplier_bill_shows_goods_bill_and_defect_record_on_one_page(): void
    {
        $supplier = Supplier::firstWhere('name', 'Amaron Malaysia');
        ReceiptsToBill::store(['receipt_id' => '0f9d1c2e-1111-4a5b-9c8d-000000000001', 'receipt_number' => 'GRN-9', 'po_number' => 'PO-77',
            'supplier_id' => $supplier->id, 'supplier_name' => $supplier->name, 'payment_terms_days' => 30, 'location_id' => null,
            'location_name' => 'Central warehouse', 'supplier_document' => 'DO-555', 'received_at' => today()->toDateString(),
            'total_cost' => '800.00', 'good_total' => '800.00', 'defect_total' => '200.00',
            'lines' => [['product_id' => 'x', 'product_name' => 'Amaron NS60', 'good_qty' => 4, 'defective_qty' => 1, 'defect_reason' => 'Dead cell', 'unit_cost' => '200.00']]]);
        $goods = SupplierBill::where('kind', 'goods')->firstOrFail();
        $defect = SupplierBill::where('kind', 'defects')->firstOrFail();

        $this->login('accounting');
        foreach ([$goods, $defect] as $bill) {
            Livewire::test(ManageSupplierBills::class)->mountAction(TestAction::make('view')->table($bill))
                ->assertMountedActionModalSee(['Supplier bill', 'DO-555', 'GRN-9', 'Goods bill · to pay', 'Defect record · not to pay', 'DO-555-DEF',
                    'Dead cell', 'RM 1,000.00', 'RM 800.00', 'RM 200.00', 'Balance due']);
        }
        $this->get(route('documents.print', ['system' => 'accounting', 'type' => 'supplier-bill', 'id' => $defect->id]))
            ->assertOk()->assertSee(['DO-555', 'Approved for payment by']);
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
