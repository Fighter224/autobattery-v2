<?php

namespace Tests\Feature;

use App\Backup\Backup;
use App\Backup\Shelf;
use App\Filament\Pages\BackupRecovery;
use App\Models\Logins;
use App\Support\Proofs;
use App\Systems\Accounting\Filament\Resources\OperatingExpenses\Pages\ManageOperatingExpenses;
use App\Systems\Accounting\Models\OperatingExpense;
use App\Systems\Inventory\Actions\StockLedger;
use App\Systems\Inventory\Models\Product;
use App\Systems\Sales\Actions\Invoices;
use App\Systems\Sales\Filament\Pages\NewSale;
use App\Systems\Sales\Filament\Resources\Invoices\Pages\ManageInvoices;
use App\Systems\Sales\Filament\Resources\Payments\Pages\ListPayments;
use App\Systems\Sales\Models\Customer;
use App\Systems\Sales\Models\Invoice;
use App\Systems\Sales\Models\Payment;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

/** Pictures of payments and receipts: kept privately by the system that took them, copied to HQ, brought back from HQ. */
class ProofPicturesTest extends TestCase
{
    /** A real 1×1 PNG, so the tests need no GD. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private string $storage;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/autobattery-test-'.uniqid();
        File::ensureDirectoryExists($this->storage.'/framework/views');
        $this->app->useStoragePath($this->storage);
        config(['view.compiled' => $this->storage.'/framework/views']);

        Logins\HqUser::create(['name' => 'Aina', 'email' => 'aina@test.my', 'password' => 'secret123', 'role' => 'admin']);
        $this->syncAll();
        $branch = DB::connection('hq')->table('locations')->where('location_type', 'branch')->orderBy('code')->value('id');
        $product = Product::where('sku', 'AM-NS60')->firstOrFail();
        $this->invoice = $this->issued('INV-1', $branch, $product);
        $this->login('sales');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    /** An issued invoice of RM 500, not paid yet. */
    private function issued(string $number, string $branch, Product $product): Invoice
    {
        $invoice = Invoice::create(['invoice_number' => $number, 'customer_id' => Customer::firstOrCreate(['name' => 'Ali'])->id,
            'location_ref' => $branch, 'status' => 'draft']);
        $invoice->items()->create(['product_ref' => $product->id, 'sku' => 'AM-NS60', 'description' => 'Amaron NS60', 'quantity' => 2,
            'unit_price' => 250, 'net_amount' => 0]);
        StockLedger::move($branch, $product->id, 'adjustment', 2);
        Invoices::issue($invoice);

        return $invoice;
    }

    private function login(string $system): void
    {
        Filament::setCurrentPanel(Filament::getPanel($system));
        $this->actingAs($this->person($system, 'aina@test.my'), $system);
    }

    private function picture(string $name = 'screenshot.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(self::PNG));
    }

    private function pay(array $data)
    {
        return Livewire::test(ManageInvoices::class)->callAction(TestAction::make('pay')->table($this->invoice->fresh()), $data);
    }

    /** What the "View picture" button shows for a payment, from the Payments list. */
    private function pictureModal(Payment $payment): string
    {
        $page = Livewire::test(ListPayments::class)->mountAction(TestAction::make('picture')->table($payment))
            ->assertActionMounted(TestAction::make('picture')->table($payment));

        return $page->instance()->getMountedAction()->getModalContent()->render();
    }

    public function test_e_wallet_needs_a_picture_card_does_not(): void
    {
        $this->pay(['method' => 'ewallet'])->assertHasActionErrors(['proof' => 'required']);
        $this->assertSame(0, Payment::count());

        $this->pay(['method' => 'card', 'reference_no' => 'SLIP-1'])->assertHasNoActionErrors();
        $this->assertNull(Payment::sole()->proof_path);
        // A slip number used before is pointed out (not refused).
        $this->assertSame('INV-1', Invoices::referenceUsed(' SLIP-1 '));
        $this->assertNull(Invoices::referenceUsed('SLIP-2'));

        $this->invoice = $this->issued('INV-2', $this->invoice->location_ref, Product::where('sku', 'AM-NS60')->firstOrFail());
        $this->pay(['method' => 'ewallet', 'proof' => $this->picture()])->assertHasNoActionErrors();
        $this->assertSame(2, Payment::count());
    }

    public function test_picture_is_kept_privately_and_hq_gets_a_checked_copy(): void
    {
        $this->pay(['method' => 'transfer', 'proof' => $this->picture()])->assertHasNoActionErrors();
        $path = Payment::sole()->proof_path;

        $this->assertMatchesRegularExpression('#^sales/\d{4}/\d{2}/[0-9a-f-]{36}\.(png|jpg)$#', $path);
        $this->assertFileExists($this->storage.'/app/private/proofs/'.$path);
        $this->assertFileDoesNotExist(public_path('storage/proofs/'.$path));
        // The event went to HQ with the payment, and HQ kept the same bytes.
        $event = DB::connection('sales')->table('link_outbox')->where(['destination' => 'hq', 'kind' => 'proof.stored'])->sole();
        $this->assertSame('sent', $event->status);
        $this->assertArrayNotHasKey('data', json_decode($event->payload, true), 'the picture is not kept in the outbox');
        $this->assertSame(hash_file('sha256', Proofs::here($path)), hash_file('sha256', $this->storage.'/app/private/proofs-at-hq/'.$path));

        // Sent twice (a retry): still one good copy. A damaged one is refused.
        $payload = json_decode($event->payload, true);
        Proofs::keepAtHq(Proofs::attach('proof.stored', $payload));
        $this->expectException(\InvalidArgumentException::class);
        Proofs::keepAtHq(['data' => base64_encode('not it')] + Proofs::attach('proof.stored', $payload));
    }

    public function test_a_file_that_is_not_a_picture_is_refused(): void
    {
        $this->pay(['method' => 'ewallet', 'proof' => UploadedFile::fake()->createWithContent('slip.pdf', '%PDF-1.4 not a picture')])
            ->assertHasActionErrors(['proof']);
        // Even with a picture's name, the bytes are checked.
        $this->expectExceptionMessage('photo or screenshot');
        Proofs::store('sales', UploadedFile::fake()->createWithContent('slip.png', 'GIF89a nonsense'));
    }

    public function test_view_picture_falls_back_to_hq_then_says_it_cannot(): void
    {
        $this->pay(['method' => 'ewallet', 'proof' => $this->picture()])->assertHasNoActionErrors();
        $payment = Payment::sole();
        $this->assertStringContainsString('data:image/png;base64,', $this->pictureModal($payment));

        // Seen from another computer while Sales is off: HQ's copy is shown.
        config(['autobattery.systems' => ['hq', 'accounting'], 'autobattery.urls.sales' => 'http://127.0.0.1:9']);
        $found = Proofs::fetch($payment->proof_path);
        $this->assertSame(['ok', 'hq'], [$found['state'], $found['from']]);
        // HQ is off too.
        config(['autobattery.pretend_offline' => ['hq']]);
        $this->assertSame('offline', Proofs::fetch($payment->proof_path)['state']);

        // An older payment without a picture.
        config(['autobattery.systems' => ['hq', 'procurement', 'inventory', 'sales', 'accounting'], 'autobattery.pretend_offline' => []]);
        $this->invoice = $this->issued('INV-2', $this->invoice->location_ref, Product::where('sku', 'AM-NS60')->firstOrFail());
        $old = Invoices::pay($this->invoice->fresh(), 500, 'transfer', 'IBG1', null, null);
        $this->assertStringContainsString('No picture (recorded before pictures were added)', $this->pictureModal($old));
        // The same button on each payment in the invoice's view.
        $index = $this->invoice->payments()->pluck('id')->search($old->id);
        $nested = Livewire::test(ManageInvoices::class)->mountAction(TestAction::make('view')->table($this->invoice))
            ->mountAction(TestAction::make('picture')->schemaComponent("payments.$index.proof_path", 'mountedActionSchema0'));
        $this->assertTrue($nested->instance()->getMountedAction()->getRecord()->is($old));
        $this->assertStringContainsString('No picture', $nested->instance()->getMountedAction()->getModalContent()->render());
    }

    public function test_picture_cannot_be_fetched_offers_try_again(): void
    {
        $this->pay(['method' => 'ewallet', 'proof' => $this->picture()])->assertHasNoActionErrors();
        $payment = Payment::sole();
        File::delete(Proofs::here($payment->proof_path));
        config(['autobattery.pretend_offline' => ['hq']]);
        $this->assertStringContainsString("Picture can't be fetched", $this->pictureModal($payment));

        // HQ is back: the picture is shown, and saved on this computer again.
        config(['autobattery.pretend_offline' => []]);
        $this->assertStringContainsString('data:image/png;base64,', $this->pictureModal($payment));
        $this->assertFileExists(Proofs::here($payment->proof_path));
    }

    public function test_new_sale_by_e_wallet_needs_a_picture(): void
    {
        DB::connection('inventory')->table('stock_balances')->where(['location_ref' => $this->invoice->location_ref])->update(['on_hand' => 5]);
        $sale = fn (array $extra) => Livewire::test(NewSale::class)
            ->set('data.location_ref', $this->invoice->location_ref)->set('data.walk_in', true)
            ->set('data.items', [['product_ref' => $this->invoice->items()->value('product_ref'), 'quantity' => 1, 'unit_price' => 250, 'discount' => 0]])
            ->set('data.method', 'ewallet')->fill(collect($extra)->mapWithKeys(fn ($v, $k) => ["data.$k" => $v])->all())
            ->call('complete');

        $sale([])->assertHasErrors(['data.proof' => 'required']);
        $sale(['proof' => $this->picture()])->assertHasNoErrors();
        $this->assertFileExists(Proofs::here(Payment::where('method', 'ewallet')->sole()->proof_path));
    }

    public function test_restore_brings_back_pictures_from_hq(): void
    {
        $this->pay(['method' => 'ewallet', 'proof' => $this->picture()])->assertHasNoActionErrors();
        $path = Payment::sole()->proof_path;
        Backup::make('sales', 'Test');
        $backup = Shelf::hq()->list('sales')[0];

        // The computer's pictures are lost.
        File::deleteDirectory($this->storage.'/app/private/proofs');
        Livewire::test(BackupRecovery::class)->callAction('restore', arguments: ['id' => $backup['id'], 'here' => false])
            ->assertNotified('Backup restored');
        $this->assertFileExists(Proofs::here($path));
        $this->assertSame(['back' => 0, 'missing' => 0, 'hq_off' => false], Proofs::bringBack('sales'));

        // HQ's page counts the pictures it keeps.
        $this->login('sales');
        Filament::setCurrentPanel(Filament::getPanel('hq'));
        $this->actingAs(Logins\HqUser::firstOrFail(), 'hq');
        $this->assertSame(1, Proofs::countAtHq('sales'));
        Livewire::test(BackupRecovery::class)->assertSee('1 picture of payments and receipts at HQ');
    }

    public function test_expense_receipt_picture_is_optional(): void
    {
        $this->login('accounting');
        $location = DB::connection('hq')->table('locations')->value('id');
        $expense = ['category' => 'utilities', 'location_ref' => $location, 'description' => 'Electric bill', 'amount' => 120, 'incurred_at' => today()->toDateString()];
        Livewire::test(ManageOperatingExpenses::class)->callAction('create', $expense)->assertHasNoActionErrors();
        Livewire::test(ManageOperatingExpenses::class)->callAction('create', ['description' => 'Water bill', 'proof' => $this->picture('receipt.png')] + $expense)
            ->assertHasNoActionErrors();
        $this->assertSame([null, true], [OperatingExpense::where('description', 'Electric bill')->value('proof_path'),
            filled(OperatingExpense::where('description', 'Water bill')->value('proof_path'))]);
        $this->assertSame('submitted', OperatingExpense::where('description', 'Water bill')->value('status'));
        $this->assertFileExists(Proofs::atHq(OperatingExpense::where('description', 'Water bill')->value('proof_path')));
    }
}
