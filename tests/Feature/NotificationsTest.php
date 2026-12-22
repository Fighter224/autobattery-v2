<?php

namespace Tests\Feature;

use App\Link\Outbox;
use App\Link\Sync;
use App\Models\Logins;
use App\Support\Alerts;
use App\Support\Notices;
use App\Systems\Accounting\Actions\Bills;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Hq\Models\Location;
use App\Systems\Inventory\Actions\Deliveries;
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
use Filament\Notifications\Livewire\DatabaseNotifications;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** The bell: messages between Procurement, Inventory, Sales and Accounting (not HQ). */
class NotificationsTest extends TestCase
{
    private const WAREHOUSE = 'c17edd88-9e88-5cf5-b79d-02f0293a2ad4';

    private string $branch;

    private string $otherBranch;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->branch, $this->otherBranch] = Location::where('location_type', 'branch')->orderBy('code')->limit(2)->pluck('id')->all();
        Logins\HqUser::create(['name' => 'Aina', 'email' => 'aina@test.my', 'password' => 'secret123', 'role' => 'admin']);
        Logins\HqUser::create(['name' => 'Ali', 'email' => 'ali@test.my', 'password' => 'secret123', 'role' => 'storekeeper', 'location_id' => self::WAREHOUSE]);
        Logins\HqUser::create(['name' => 'Siti', 'email' => 'siti@test.my', 'password' => 'secret123', 'role' => 'cashier', 'location_id' => $this->branch]);
        Logins\HqUser::create(['name' => 'Wong', 'email' => 'wong@test.my', 'password' => 'secret123', 'role' => 'cashier', 'location_id' => $this->otherBranch]);
        Logins\HqUser::create(['name' => 'Raj', 'email' => 'raj@test.my', 'password' => 'secret123', 'role' => 'accountant']);
        $this->syncAll();
    }

    /** Messages in one system, by email of the user. */
    private function inbox(string $system): array
    {
        $model = 'App\\Models\\Logins\\'.ucfirst($system).'User';
        $out = [];
        foreach ($model::all() as $user) {
            $out[$user->email] = $user->notifications()->get()->map(fn ($n) => $n->data['title'])->all();
        }

        return array_filter($out);
    }

    private function order(): PurchaseOrder
    {
        $product = Product::where('sku', 'AM-NS60')->firstOrFail();
        $supplier = Supplier::create(['name' => 'Amaron Malaysia', 'payment_terms_days' => 30]);
        SupplierPrices::set($supplier, $product->id, 200);
        $po = PurchaseOrder::create(['po_number' => 'PO-0012', 'supplier_id' => $supplier->id, 'location_ref' => self::WAREHOUSE, 'status' => 'draft']);
        $po->lines()->create(['product_ref' => $product->id, 'ordered_qty' => 10, 'unit_cost' => 0]);
        PurchaseOrders::markOrdered($po);

        return $po->fresh('lines');
    }

    public function test_order_delivery_and_bill_reach_the_right_people(): void
    {
        $po = $this->order();
        $inv = $this->inbox('inventory');
        $this->assertSame(['PO-0012 coming to '.Location::find(self::WAREHOUSE)->name.', 10 units'], $inv['ali@test.my']);
        $this->assertArrayHasKey('aina@test.my', $inv, 'staff with no location get every location');
        $this->assertArrayNotHasKey('siti@test.my', $inv, 'cashiers cannot open Inventory');

        Deliveries::receive(IncomingOrder::find($po->id), 'DO-7', [$po->lines->first()->id => ['good' => 8, 'defective' => 2, 'reason' => 'Dead cell']], 'Ali');
        $grn = Receipt::sole()->receipt_number;
        $this->assertSame(["$grn from Amaron Malaysia: 8 good, 2 defective"], $this->inbox('procurement')['aina@test.my']);
        $acc = $this->inbox('accounting');
        $this->assertSame(['New supplier bill RM 1,600.00 for Amaron Malaysia'], $acc['raj@test.my']);
        $data = Logins\AccountingUser::where('email', 'raj@test.my')->first()->notifications()->first()->data;
        $this->assertStringContainsString('defect record RM 400.00', $data['body']);
        $this->assertSame('/accounting/supplier-bills?search=DO-7', $data['actions'][0]['url']);
    }

    public function test_same_message_twice_is_kept_once(): void
    {
        $p = ['key' => 'k-1', 'title' => 'Hello', 'body' => 'x', 'from' => 'inventory', 'link' => null, 'location_id' => null];
        Notices::receive('sales', $p);
        Notices::receive('sales', $p);
        $this->assertSame(1, Logins\SalesUser::where('email', 'siti@test.my')->first()->notifications()->count());
    }

    public function test_location_scoping(): void
    {
        Notices::send('inventory', 'sales', 'loc-1', 'For one branch', 'x', null, $this->branch);
        $sales = $this->inbox('sales');
        $this->assertArrayHasKey('siti@test.my', $sales);
        $this->assertArrayHasKey('aina@test.my', $sales);
        $this->assertArrayNotHasKey('wong@test.my', $sales);
    }

    public function test_messages_wait_while_the_other_system_is_off(): void
    {
        config(['autobattery.pretend_offline' => ['sales']]);
        Notices::send('inventory', 'sales', 'off-1', 'While off', 'x');
        $this->assertSame(1, Outbox::waiting('inventory'));
        $this->assertSame([], $this->inbox('sales'));

        config(['autobattery.pretend_offline' => []]);
        DB::connection('inventory')->table('link_outbox')->update(['next_attempt_at' => null]);
        Sync::run('inventory');
        $this->assertSame(0, Outbox::waiting('inventory'));
        $this->assertSame(['While off'], $this->inbox('sales')['siti@test.my']);
    }

    public function test_low_stock_once_a_day(): void
    {
        $product = Product::where('sku', 'AM-NS60')->firstOrFail();
        StockBalance::create(['location_ref' => $this->branch, 'product_id' => $product->id, 'on_hand' => 3, 'reorder_level' => 5]);
        Artisan::call('autobattery:notify-daily');
        Artisan::call('autobattery:notify-daily');
        $title = 'AM-NS60 low at '.Location::find($this->branch)->name.': 3 left';
        $this->assertSame([$title], $this->inbox('sales')['siti@test.my']);
        $this->assertArrayNotHasKey('wong@test.my', $this->inbox('sales'));
        $this->assertSame([$title], $this->inbox('procurement')['aina@test.my']);
        $this->assertSame('/inventory/stock-balances?search=AM-NS60',
            Logins\SalesUser::where('email', 'siti@test.my')->first()->notifications()->first()->data['actions'][0]['url']);

        // The next day it is sent again.
        $this->travel(1)->days();
        Artisan::call('autobattery:notify-daily');
        $this->assertCount(2, $this->inbox('sales')['siti@test.my']);
    }

    public function test_bills_due_once_a_day_and_expense_to_approve(): void
    {
        $bill = SupplierBill::create(['bill_number' => 'INV-9', 'supplier_ref' => self::WAREHOUSE, 'bill_date' => today()->subDays(40),
            'due_date' => today()->subDays(2), 'amount' => 500, 'paid_amount' => 0, 'status' => 'unpaid']);
        Artisan::call('autobattery:notify-daily');
        Artisan::call('autobattery:notify-daily');
        $this->assertSame(['Supplier bills to pay: 1 overdue, RM 500.00'], $this->inbox('accounting')['raj@test.my']);

        $raj = Logins\AccountingUser::where('email', 'raj@test.my')->first();
        Bills::submitExpense(['category' => 'utilities', 'location_ref' => $this->branch, 'description' => 'Electricity', 'amount' => 320,
            'incurred_at' => today()->toDateString()], $raj->id, null);
        $acc = $this->inbox('accounting');
        $this->assertContains('Expense to approve: RM 320.00', $acc['aina@test.my']);
        $this->assertNotContains('Expense to approve: RM 320.00', $acc['raj@test.my'], 'only managers approve');

        // Paid: no more reminders.
        $bill->update(['status' => 'paid', 'paid_amount' => 500]);
        $this->travel(1)->days();
        Artisan::call('autobattery:notify-daily');
        $this->assertCount(1, $this->inbox('accounting')['raj@test.my']);
    }

    public function test_send_to_another_system_from_a_purchase_order(): void
    {
        $po = $this->order();
        Filament::setCurrentPanel(Filament::getPanel('procurement'));
        $this->actingAs(Logins\ProcurementUser::where('email', 'aina@test.my')->firstOrFail(), 'procurement');
        Livewire::test(ManagePurchaseOrders::class)
            ->callAction(TestAction::make('sendToSystem')->table($po), ['to' => 'accounting', 'message' => 'Supplier will send a credit note.'])
            ->assertHasNoActionErrors();
        $n = Logins\AccountingUser::where('email', 'raj@test.my')->first()->notifications()->sole();
        $this->assertSame('Aina (Procurement): PO-0012 · Amaron Malaysia', $n->data['title']);
        $this->assertSame('Supplier will send a credit note.', $n->data['body']);
        $this->assertSame('/procurement/purchase-orders?search=PO-0012', $n->data['actions'][0]['url']);
    }

    public function test_bell_in_the_four_systems_but_not_hq(): void
    {
        $this->assertFalse(Filament::getPanel('hq')->hasDatabaseNotifications());
        foreach (Notices::SYSTEMS as $system) {
            $this->assertTrue(Filament::getPanel($system)->hasDatabaseNotifications(), $system);
        }
        $this->actingAs(Logins\SalesUser::where('email', 'siti@test.my')->firstOrFail(), 'sales');
        $this->get('/sales')->assertOk()->assertSee('fi-topbar-database-notifications-btn', false);

        // The bell lists the message; "Mark all as read" works.
        Filament::setCurrentPanel(Filament::getPanel('sales'));
        Notices::send('inventory', 'sales', 'bell-1', 'NS60 low at your branch', '2 left', ['inventory', 'stock-balances']);
        Livewire::test(DatabaseNotifications::class)->assertSee('NS60 low at your branch')->call('markAllNotificationsAsRead');
        $this->assertSame(0, Logins\SalesUser::where('email', 'siti@test.my')->first()->unreadNotifications()->count());
    }

    public function test_old_messages_are_deleted_and_demo_is_quiet(): void
    {
        Notices::send('sales', 'sales', 'old-1', 'Old', 'x');
        $this->travel(31)->days();
        Notices::send('sales', 'sales', 'new-1', 'New', 'x');
        Artisan::call('autobattery:notify-daily');
        $this->assertSame(['New'], $this->inbox('sales')['siti@test.my']);

        Notices::quietly(fn () => Notices::send('sales', 'sales', 'quiet-1', 'Quiet', 'x'));
        Notices::quietly(fn () => Notices::send('inventory', 'procurement', 'quiet-2', 'Quiet', 'x'));
        $this->assertSame(['New'], $this->inbox('sales')['siti@test.my']);
        $this->assertSame(0, DB::connection('inventory')->table('link_outbox')->where('kind', 'notify')->count());
    }

    public function test_alerts_daily_is_safe_for_every_system(): void
    {
        foreach (Notices::SYSTEMS as $system) {
            $this->assertIsInt(Alerts::daily($system));
        }
    }
}
