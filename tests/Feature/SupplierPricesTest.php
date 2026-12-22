<?php

namespace Tests\Feature;

use App\Models\Logins;
use App\Systems\Inventory\Models\Product;
use App\Systems\Procurement\Actions\SupplierPrices;
use App\Systems\Procurement\Filament\Resources\PurchaseOrders\Pages\ManagePurchaseOrders;
use App\Systems\Procurement\Filament\Resources\Suppliers\Pages\ManageSupplierProducts;
use App\Systems\Procurement\Filament\Resources\Suppliers\SupplierResource;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\Supplier;
use App\Systems\Procurement\Models\SupplierProduct;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** Purchase orders take products and costs from the supplier's price list. */
class SupplierPricesTest extends TestCase
{
    private const WAREHOUSE = 'c17edd88-9e88-5cf5-b79d-02f0293a2ad4';

    private Product $amaron;

    private Product $other;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Logins\HqUser::create(['name' => 'Aina', 'email' => 'aina@test.my', 'password' => 'secret123', 'role' => 'admin']);
        $this->amaron = Product::where('sku', 'AM-NS60')->firstOrFail();
        $this->amaron->update(['selling_price' => 250]);
        $this->other = Product::where('sku', '!=', 'AM-NS60')->orderBy('sku')->firstOrFail();
        $this->syncAll();
        $this->supplier = Supplier::create(['name' => 'Amaron Malaysia', 'payment_terms_days' => 45]);
        Filament::setCurrentPanel(Filament::getPanel('procurement'));
        $this->actingAs(Logins\ProcurementUser::where('email', 'aina@test.my')->firstOrFail(), 'procurement');
    }

    public function test_price_list_page_sets_cost_and_warns_on_odd_costs(): void
    {
        $this->get(SupplierResource::getUrl('prices', ['record' => $this->supplier], panel: 'procurement'))->assertOk()->assertSee('Products &amp; prices', false);
        Livewire::test(ManageSupplierProducts::class, ['record' => $this->supplier->getKey()])
            ->callTableAction('create', data: ['product_ref' => $this->amaron->id, 'unit_cost' => 170, 'active' => true])
            ->assertHasNoTableActionErrors();
        $price = SupplierProduct::firstOrFail();
        $this->assertSame('170.00', (string) $price->unit_cost);
        $this->assertNotNull($price->price_changed_at);

        // A new cost moves the date; zero or not below the selling price only warns.
        Carbon::setTestNow(now()->addDay());
        $this->assertSame('Check this: the cost is zero.', SupplierPrices::warning($this->amaron->id, 0));
        $this->assertStringContainsString('not below the selling price', SupplierPrices::warning($this->amaron->id, 260));
        $this->assertNull(SupplierPrices::warning($this->amaron->id, 170));
        SupplierPrices::set($this->supplier, $this->amaron->id, 260);
        $this->assertTrue($price->fresh()->price_changed_at->gt($price->price_changed_at));
        Carbon::setTestNow();
    }

    public function test_only_managers_and_admins_can_change_prices(): void
    {
        SupplierPrices::set($this->supplier, $this->amaron->id, 170);
        $price = SupplierProduct::firstOrFail();
        Logins\HqUser::create(['name' => 'Faizal', 'email' => 'faizal@test.my', 'password' => 'secret123', 'role' => 'storekeeper']);
        Logins\HqUser::create(['name' => 'Mira', 'email' => 'mira@test.my', 'password' => 'secret123', 'role' => 'manager']);
        $this->syncAll();

        // A storekeeper sees the list but has no Add or Change button.
        $this->actingAs(Logins\ProcurementUser::where('email', 'faizal@test.my')->firstOrFail(), 'procurement');
        Livewire::test(ManageSupplierProducts::class, ['record' => $this->supplier->getKey()])
            ->assertCanSeeTableRecords([$price])->assertSee('Only managers and admins can change prices.')
            ->assertTableActionHidden('create')->assertTableActionHidden('edit', $price);

        // A manager can change the cost.
        $this->actingAs(Logins\ProcurementUser::where('email', 'mira@test.my')->firstOrFail(), 'procurement');
        Livewire::test(ManageSupplierProducts::class, ['record' => $this->supplier->getKey()])
            ->assertTableActionVisible('create')
            ->callTableAction('edit', $price, data: ['unit_cost' => 180, 'active' => true])->assertHasNoTableActionErrors();
        $this->assertSame('180.00', (string) $price->fresh()->unit_cost);
    }

    public function test_order_line_takes_cost_from_price_list(): void
    {
        SupplierPrices::set($this->supplier, $this->amaron->id, 170);

        // The cost sent from the form (or forged) is replaced by the price list.
        Livewire::test(ManagePurchaseOrders::class)->callAction('create', [
            'supplier_id' => $this->supplier->id, 'location_ref' => self::WAREHOUSE,
            'lines' => [['product_ref' => $this->amaron->id, 'ordered_qty' => 4, 'unit_cost' => 1]],
        ])->assertHasNoActionErrors();
        $line = PurchaseOrder::firstOrFail()->lines()->firstOrFail();
        $this->assertSame('170.00', (string) $line->unit_cost);
        // The draft opens for editing with its saved line.
        Livewire::test(ManagePurchaseOrders::class)->mountTableAction('edit', PurchaseOrder::firstOrFail())->assertOk()
            ->callMountedTableAction()->assertHasNoTableActionErrors();

        // A later price change leaves the saved order alone.
        SupplierPrices::set($this->supplier, $this->amaron->id, 190);
        $line->update(['ordered_qty' => 6]);
        $this->assertSame('170.00', (string) $line->fresh()->unit_cost);
    }

    public function test_product_the_supplier_does_not_sell_is_refused(): void
    {
        SupplierPrices::set($this->supplier, $this->amaron->id, 170);

        Livewire::test(ManagePurchaseOrders::class)->callAction('create', [
            'supplier_id' => $this->supplier->id, 'location_ref' => self::WAREHOUSE,
            'lines' => [['product_ref' => $this->other->id, 'ordered_qty' => 4, 'unit_cost' => 50]],
        ])->assertHasActionErrors();
        $this->assertSame(0, PurchaseOrder::count());

        // Saved directly, the line is refused too.
        $po = PurchaseOrder::create(['po_number' => 'PO-T1', 'supplier_id' => $this->supplier->id, 'location_ref' => self::WAREHOUSE, 'status' => 'draft']);
        $this->expectException(ValidationException::class);
        $po->lines()->create(['product_ref' => $this->other->id, 'ordered_qty' => 2, 'unit_cost' => 50]);
    }
}
