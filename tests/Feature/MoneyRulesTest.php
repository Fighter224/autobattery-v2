<?php

namespace Tests\Feature;

use App\Link\Outbox;
use App\Systems\Accounting\Actions\Bills;
use App\Systems\Accounting\Actions\ProfitAndLoss;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Accounting\Models\SupplierPayment;
use App\Systems\Inventory\Actions\StockLedger;
use App\Systems\Inventory\Models\Product;
use App\Systems\Inventory\Models\StockBalance;
use App\Systems\Sales\Actions\CounterSale;
use App\Systems\Sales\Actions\Invoices;
use App\Systems\Sales\Filament\Pages\NewSale;
use App\Systems\Sales\Models\Invoice;
use App\Systems\Sales\Models\Payment;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** Money is taken once, and a sale and its cost are always in the same month. */
class MoneyRulesTest extends TestCase
{
    private string $branch;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-30 10:00:00');
        $this->syncAll();
        $this->branch = DB::connection('hq')->table('locations')->where('location_type', 'branch')->orderBy('code')->value('id');
        $this->product = Product::where('sku', 'AM-NS60')->firstOrFail();
        $this->product->update(['selling_price' => 250]);
        StockLedger::move($this->branch, $this->product->id, 'receipt', 10, ['unit_cost' => '100']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sellOneToPayLater(): Invoice
    {
        return CounterSale::complete(['walk_in' => true, 'location_ref' => $this->branch, 'pay_later' => true,
            'items' => [['product_ref' => $this->product->id, 'quantity' => 1, 'unit_price' => 250]]], null);
    }

    /** @return array{0: float, 1: float} sales and their cost in a month */
    private function month(string $first): array
    {
        $pl = ProfitAndLoss::for($first, Carbon::parse($first)->endOfMonth()->toDateString());

        return [$pl['revenue'], $pl['cost_of_sales']];
    }

    private function refused(callable $do, string $why): void
    {
        try {
            $do();
        } catch (ValidationException $e) {
            $this->assertStringContainsString($why, $e->getMessage());

            return;
        }
        $this->fail("Not refused: $why");
    }

    public function test_two_people_cannot_pay_the_same_bill_or_invoice(): void
    {
        $id = $this->sellOneToPayLater()->id;
        [$first, $second, $third] = [Invoice::find($id), Invoice::find($id), Invoice::find($id)]; // three screens opened before anyone paid
        Invoices::pay($first, 250, 'cash', null, null, null);
        $this->refused(fn () => Invoices::pay($second, 250, 'cash', null, null, null), 'already paid');
        $this->refused(fn () => Invoices::cancel($third), 'has payments');
        $this->assertSame([1, '250.00'], [Payment::count(), Invoice::find($id)->paid_total]);

        $id = SupplierBill::create(['supplier_ref' => $this->branch, 'bill_number' => 'B-1', 'bill_date' => today(), 'due_date' => today(),
            'amount' => 1000, 'paid_amount' => 0, 'status' => 'unpaid'])->id;
        [$first, $second, $third] = [SupplierBill::find($id), SupplierBill::find($id), SupplierBill::find($id)];
        Bills::pay($first, 1000, 'transfer', null, '2026-12-30', null);
        $this->refused(fn () => Bills::pay($second, 1000, 'transfer', null, '2026-12-30', null), 'already paid');
        $this->refused(fn () => Bills::void($third), 'Only an unpaid bill');
        $this->assertSame([1, '1000.00', 'paid'], [SupplierPayment::count(), SupplierBill::find($id)->paid_amount, SupplierBill::find($id)->status]);
    }

    public function test_cancelling_an_old_invoice_takes_its_sale_and_its_cost_from_the_same_month(): void
    {
        $invoice = $this->sellOneToPayLater();
        $this->assertSame([250.0, 100.0], $this->month('2026-12-01'));
        Carbon::setTestNow('2027-01-05 10:00:00');
        Invoices::cancel($invoice);
        $this->assertSame([[0.0, 0.0], [0.0, 0.0]], [$this->month('2026-12-01'), $this->month('2027-01-01')]);
    }

    public function test_the_cost_is_in_the_month_of_the_sale_when_inventory_was_off(): void
    {
        config(['autobattery.pretend_offline' => ['inventory']]);
        $this->sellOneToPayLater();
        config(['autobattery.pretend_offline' => []]);
        Carbon::setTestNow('2027-01-02 09:00:00');
        Outbox::send('sales');
        $this->assertSame([[250.0, 100.0], [0.0, 0.0]], [$this->month('2026-12-01'), $this->month('2027-01-01')]);
    }

    public function test_a_cancelled_sale_comes_back_at_the_cost_it_left_with(): void
    {
        $invoice = $this->sellOneToPayLater();
        StockLedger::move($this->branch, $this->product->id, 'receipt', 9, ['unit_cost' => '200']);
        Invoices::cancel($invoice);
        $balance = StockBalance::where('location_ref', $this->branch)->sole();
        $this->assertSame(19, $balance->on_hand);
        $this->assertEqualsWithDelta((10 * 100 + 9 * 200) / 19, (float) $balance->avg_cost, 0.01); // as if the sale never happened
    }

    public function test_a_battery_is_on_one_line_of_an_invoice(): void
    {
        $line = ['product_ref' => $this->product->id, 'quantity' => 1, 'unit_price' => 250, 'discount' => 0];
        $this->refused(fn () => CounterSale::complete(['walk_in' => true, 'location_ref' => $this->branch, 'method' => 'cash', 'items' => [$line, $line]], null), 'is on two lines');
        $this->assertSame([0, 10], [Invoice::count(), (int) StockBalance::where('location_ref', $this->branch)->value('on_hand')]);

        // On the screen too.
        Filament::setCurrentPanel(Filament::getPanel('sales'));
        $this->actingAs($this->person('sales', 'boss@test.my', ['name' => 'Boss', 'role' => 'manager']), 'sales');
        $page = Livewire::test(NewSale::class)->set('data.location_ref', $this->branch)->set('data.walk_in', true)->set('data.method', 'cash');
        $page->set('data.items', ['a' => $line, 'b' => $line])->call('complete')->assertHasErrors(['data.items.a.product_ref', 'data.items.b.product_ref']);
        $page->set('data.items', ['a' => ['quantity' => 3] + $line])->call('complete')->assertHasNoErrors();
        $this->assertSame([1, 7], [Invoice::count(), (int) StockBalance::where('location_ref', $this->branch)->value('on_hand')]);
    }
}
