<?php

namespace Tests\Feature;

use App\Link\Sync;
use App\Models\Logins;
use App\Systems\Inventory\Actions\Prices;
use App\Systems\Inventory\Actions\StockLedger;
use App\Systems\Inventory\Filament\Resources\Products\Pages\ManageProducts;
use App\Systems\Inventory\Models\Product;
use App\Systems\Procurement\Actions\SupplierPrices;
use App\Systems\Procurement\Filament\Resources\BatteryCosts\Pages\ListBatteryCosts;
use App\Systems\Procurement\Models\Supplier;
use App\Systems\Sales\Actions\CounterSale;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Inventory adds a battery, Procurement its cost, an Inventory manager its selling price; only then can Sales sell it. */
class SellingPricesTest extends TestCase
{
    private const WAREHOUSE = 'c17edd88-9e88-5cf5-b79d-02f0293a2ad4';

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Logins\HqUser::create(['name' => 'Aina', 'email' => 'aina@test.my', 'password' => 'secret123', 'role' => 'manager']);
        Logins\HqUser::create(['name' => 'Ali', 'email' => 'ali@test.my', 'password' => 'secret123', 'role' => 'storekeeper', 'location_id' => self::WAREHOUSE]);
        $this->syncAll();
        $this->supplier = Supplier::create(['name' => 'Amaron Malaysia', 'payment_terms_days' => 30]);
    }

    private function signIn(string $email): void
    {
        Filament::setCurrentPanel(Filament::getPanel('inventory'));
        $this->actingAs(Logins\InventoryUser::byEmail($email), 'inventory');
    }

    private function bell(string $system, string $email): array
    {
        return ('App\\Models\\Logins\\'.ucfirst($system).'User')::byEmail($email)->notifications()->get()->map(fn ($n) => $n->data)->all();
    }

    public function test_new_battery_from_product_to_sale(): void
    {
        // A storekeeper adds it, without a price. Procurement is told.
        $this->signIn('ali@test.my');
        Livewire::test(ManageProducts::class)->callAction('create', ['sku' => 'NEW-1', 'name' => 'New battery', 'brand' => 'Amaron', 'size' => 'NS60', 'active' => true])
            ->assertHasNoActionErrors();
        $product = Product::where('sku', 'NEW-1')->sole();
        $this->assertFalse($product->hasPrice());
        $this->assertSame('New battery NEW-1: add its cost', $this->bell('procurement', 'aina@test.my')[0]['title']);
        Livewire::test(ManageProducts::class)->set('activeTab', 'needs-price')->assertCanSeeTableRecords([$product])->assertCountTableRecords(1);

        // Opened before the next sync, the message still finds the battery and its form.
        Filament::setCurrentPanel(Filament::getPanel('procurement'));
        $this->actingAs(Logins\ProcurementUser::byEmail('aina@test.my'), 'procurement');
        $link = $this->bell('procurement', 'aina@test.my')[0]['actions'][0]['url'];
        $this->assertStringStartsWith('/procurement/battery-costs?', $link);
        $this->get($link)->assertOk()->assertSee('New battery');
        parse_str(parse_url($link, PHP_URL_QUERY), $query);
        Livewire::withQueryParams($query)->test(ListBatteryCosts::class)->call('mountDefaultActions')->assertMountedActionModalSee('NEW-1: add a supplier and its cost');
        $this->signIn('ali@test.my');

        // Not for sale yet.
        $this->syncAll();
        $sale = ['walk_in' => true, 'location_ref' => self::WAREHOUSE, 'method' => 'cash', 'items' => [['product_ref' => $product->id, 'quantity' => 1, 'unit_price' => 100]]];
        app(StockLedger::class)::move(self::WAREHOUSE, $product->id, 'adjustment', 5);
        try {
            CounterSale::complete($sale, null);
            $this->fail('sold without a price');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('no selling price yet', $e->getMessage());
        }

        // Procurement sets the cost; the manager (not the storekeeper) is told once, with a button that opens the price.
        SupplierPrices::set($this->supplier, $product->id, 200);
        $this->sendCosts();
        $this->sendCosts();
        $bell = $this->bell('inventory', 'aina@test.my');
        $this->assertCount(1, $bell);
        $this->assertSame('NEW-1 costs RM 200.00: set the selling price', $bell[0]['title']);
        $this->assertStringContainsString('Suggested price: RM 260.00', $bell[0]['body']);
        $this->assertSame([], $this->bell('inventory', 'ali@test.my'));

        // Storekeepers cannot set it, on screen or behind it.
        Livewire::test(ManageProducts::class)->assertActionHidden(TestAction::make('price')->table($product));
        try {
            Prices::set($product, 260);
            $this->fail('a storekeeper set a price');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->signIn('aina@test.my');
        parse_str(parse_url($bell[0]['actions'][0]['url'], PHP_URL_QUERY), $query);
        Livewire::withQueryParams($query)->test(ManageProducts::class)->call('mountDefaultActions')
            ->assertMountedActionModalSee(['Selling price of NEW-1', 'RM 200.00', 'RM 260.00', '30% on the cost']);
        Livewire::test(ManageProducts::class)->callAction(TestAction::make('price')->table($product), ['selling_price' => 0])->assertHasActionErrors(['selling_price']);
        Livewire::test(ManageProducts::class)->callAction(TestAction::make('price')->table($product))->assertHasNoActionErrors(); // the suggestion
        $this->assertSame('260.00', $product->fresh()->selling_price);

        $this->syncAll();
        $this->assertSame('completed', CounterSale::complete(['items' => [['unit_price' => 260] + $sale['items'][0]]] + $sale, null)->status);
    }

    /** The changed costs wait a minute, to go as one message. */
    private function sendCosts(): void
    {
        $this->travel(61)->seconds();
        Sync::run('procurement');
    }

    public function test_highest_current_cost_counts_and_changes_are_told(): void
    {
        $product = Product::where('sku', 'AM-NS60')->firstOrFail(); // sells for RM 300
        $other = Supplier::create(['name' => 'Second supplier', 'payment_terms_days' => 30]);
        SupplierPrices::set($this->supplier, $product->id, 200);
        SupplierPrices::set($other, $product->id, 220);
        $this->sendCosts();
        $this->assertSame(220.0, Prices::cost($product->id));
        $this->assertSame([], $this->bell('inventory', 'aina@test.my'), 'it has a price above its cost');

        SupplierPrices::set($other, $product->id, 310);
        $this->sendCosts();
        $message = $this->bell('inventory', 'aina@test.my')[0];
        $this->assertSame('AM-NS60 now costs RM 310.00, was RM 220.00', $message['title']);
        $this->assertStringContainsString('a loss', $message['body']);
        $this->assertSame('300.00', $product->fresh()->selling_price, 'the price never changes by itself');

        // Not ordered from the second supplier any more: the first one's cost counts. No supplier: no cost.
        SupplierPrices::set($other, $product->id, 310, false);
        $this->sendCosts();
        $this->assertSame(200.0, Prices::cost($product->id));
        $this->supplier->update(['active' => false]);
        $this->assertNull(Prices::cost($product->id));
    }

    public function test_many_new_costs_make_one_message(): void
    {
        $products = Product::orderBy('sku')->limit(7)->get();
        $products->each(function (Product $p) {
            $p->update(['selling_price' => 0]);
            SupplierPrices::set($this->supplier, $p->id, 149.6);
        });
        $this->sendCosts();
        $bell = $this->bell('inventory', 'aina@test.my');
        $this->assertSame(['7 batteries need a selling price'], array_column($bell, 'title'));
        $this->assertStringEndsWith('and 2 more.', $bell[0]['body']);
        $this->assertSame('/inventory/products?tab=needs-price', $bell[0]['actions'][0]['url']);
        $this->assertSame(195.0, Prices::suggested(149.6));
    }
}
