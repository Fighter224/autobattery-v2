<?php

namespace Tests\Feature;

use App\Models\Logins\HqUser;
use App\Support\DropCopies;
use App\Support\Notices;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/** Updating a system that still has its own users table and copied lists. */
class DropCopiesTest extends TestCase
{
    private function oldVersion(array $people): void
    {
        Schema::connection('accounting')->create('users', function (Blueprint $t) {
            $t->id();
            $t->string('email');
        });
        Schema::connection('accounting')->create('link_references', fn (Blueprint $t) => $t->uuid('id'));
        foreach ($people as $id => $email) {
            DB::connection('accounting')->table('users')->insert(['id' => $id, 'email' => $email]);
        }
    }

    private function expense(?int $by, ?int $approved = null): string
    {
        $id = (string) Str::uuid();
        DB::connection('accounting')->table('operating_expenses')->insert(['id' => $id, 'category' => 'other', 'location_ref' => (string) Str::uuid(), 'description' => 'x', 'amount' => 5,
            'incurred_at' => today(), 'status' => 'submitted', 'submitted_by' => $by, 'approved_by' => $approved, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_records_keep_the_right_person(): void
    {
        $raj = HqUser::create(['name' => 'Raj', 'email' => 'raj@test.my', 'password' => 'secret123', 'role' => 'accountant'])->id;   // 1 at HQ
        $aina = HqUser::create(['name' => 'Aina', 'email' => 'aina@test.my', 'password' => 'secret123', 'role' => 'manager'])->id;   // 2 at HQ
        $this->oldVersion([1 => 'aina@test.my', 2 => 'Raj@test.my', 3 => 'gone@test.my']); // the other way round here
        $a = $this->expense(1, 2);
        $b = $this->expense(null);
        foreach ([1, 2, 3] as $id) {
            DB::connection('accounting')->table('notifications')->insert(['id' => (string) Str::uuid(), 'type' => 'x', 'notifiable_type' => 'y', 'notifiable_id' => $id, 'data' => "for $id"]);
        }

        DropCopies::from('accounting');
        $row = fn (string $id) => DB::connection('accounting')->table('operating_expenses')->where('id', $id)->first();
        $this->assertEquals([$aina, $raj], [$row($a)->submitted_by, $row($a)->approved_by]);
        $this->assertNull($row($b)->submitted_by);
        $this->assertEquals(['for 1' => $aina, 'for 2' => $raj], DB::connection('accounting')->table('notifications')->pluck('notifiable_id', 'data')->all());
        $this->assertFalse(Schema::connection('accounting')->hasTable('users'));
        $this->assertFalse(Schema::connection('accounting')->hasTable('link_references'));
        DropCopies::from('accounting'); // nothing left to do
    }

    public function test_nothing_changes_when_hq_is_off_or_does_not_know_someone(): void
    {
        HqUser::create(['name' => 'Raj', 'email' => 'raj@test.my', 'password' => 'secret123', 'role' => 'accountant']);
        $this->oldVersion([1 => 'raj@test.my', 2 => 'gone@test.my']);
        $id = $this->expense(2);
        foreach ([['hq'], []] as $off) {
            config(['autobattery.pretend_offline' => $off]);
            try {
                DropCopies::from('accounting');
                $this->fail('the users table was removed');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($off ? 'HQ must be on' : 'gone@test.my', $e->getMessage());
            }
            $this->assertTrue(Schema::connection('accounting')->hasTable('users'));
            $this->assertEquals(2, DB::connection('accounting')->table('operating_expenses')->where('id', $id)->value('submitted_by'));
        }
    }

    public function test_bell_messages_wait_while_hq_cannot_say_who_gets_them(): void
    {
        HqUser::create(['name' => 'Raj', 'email' => 'raj@test.my', 'password' => 'secret123', 'role' => 'accountant']);
        config(['autobattery.pretend_offline' => ['hq']]);
        Notices::send('accounting', 'accounting', 'k1', 'Own message', 'text');
        Notices::send('sales', 'accounting', 'k2', 'From Sales', 'text');
        $titles = fn () => $this->person('accounting', 'raj@test.my')->notifications()->get()->map(fn ($n) => $n->data['title'])->sort()->values()->all();
        $this->assertSame([], $titles());

        config(['autobattery.pretend_offline' => []]);
        $this->travel(2)->minutes();
        $this->syncAll();
        $this->assertSame(['From Sales', 'Own message'], $titles());
        $this->travel(2)->hours();
        $this->syncAll();
        $this->assertCount(2, $titles());
    }

    /** Inventory and Procurement with their old copies of each other's orders and deliveries. */
    public function test_orders_and_receipt_lines_move_without_losing_a_delivery(): void
    {
        [$inventory, $procurement] = [DB::connection('inventory'), DB::connection('procurement')];
        [$order, $line, $delivery, $receiptLine] = array_map(fn () => (string) Str::uuid(), range(1, 4));
        $product = $inventory->table('products')->value('id');
        $now = ['created_at' => now(), 'updated_at' => now()];
        // Back to the tables as they were.
        foreach (['delivery_lines', 'deliveries'] as $table) {
            Schema::connection('inventory')->drop($table);
        }
        (require database_path('migrations/inventory/2026_12_22_120000_create_incoming_orders_tables.php'))->up();
        (require database_path('migrations/inventory/2026_12_31_100000_add_will_replace_to_delivery_lines.php'))->up();
        $inventory->table('incoming_orders')->insert(['id' => $order, 'po_number' => 'PO-9', 'supplier_name' => 'S', 'location_ref' => $order, 'status' => 'open'] + $now);
        $inventory->table('incoming_order_lines')->insert(['id' => $line, 'incoming_order_id' => $order, 'product_id' => $product, 'ordered_qty' => 5, 'received_qty' => 3, 'unit_cost' => 10] + $now);
        $inventory->table('deliveries')->insert(['id' => $delivery, 'incoming_order_id' => $order, 'location_ref' => $order, 'supplier_document' => 'D1', 'received_at' => now()] + $now);
        $inventory->table('delivery_lines')->insert(['id' => $receiptLine, 'delivery_id' => $delivery, 'incoming_order_line_id' => $line, 'product_id' => $product, 'good_qty' => 3, 'defective_qty' => 1, 'unit_cost' => 10] + $now);

        $move = require database_path('migrations/inventory/2026_12_31_130000_read_orders_from_procurement.php');
        $move->up();
        $move->up(); // again after a stop halfway: nothing more changes
        $this->assertSame([$order], $inventory->table('deliveries')->pluck('purchase_order_ref')->all());
        $this->assertSame([$line], $inventory->table('delivery_lines')->pluck('purchase_order_line_ref')->all());
        $this->assertFalse(Schema::connection('inventory')->hasTable('incoming_orders'));
        $this->assertSame([], $inventory->select('pragma foreign_key_check'));

        // Procurement gives up its lines only when Inventory is on and has the same ones.
        Schema::connection('procurement')->create('receipt_lines', function (Blueprint $t) {
            $t->uuid('receipt_id');
            $t->uuid('purchase_order_line_id');
            $t->integer('good_qty');
            $t->integer('defective_qty');
        });
        $procurement->table('receipt_lines')->insert(['receipt_id' => strtoupper($delivery), 'purchase_order_line_id' => $line, 'good_qty' => 4, 'defective_qty' => 1]);
        $this->assertThrows(fn () => DropCopies::receiptLines(), RuntimeException::class, 'would lose data');
        $procurement->table('receipt_lines')->update(['good_qty' => 3]);
        config(['autobattery.pretend_offline' => ['inventory']]);
        $this->assertThrows(fn () => DropCopies::receiptLines(), RuntimeException::class, 'Inventory must be on');
        $this->assertTrue(Schema::connection('procurement')->hasTable('receipt_lines'));
        config(['autobattery.pretend_offline' => []]);
        DropCopies::receiptLines();
        $this->assertFalse(Schema::connection('procurement')->hasTable('receipt_lines'));
    }
}
