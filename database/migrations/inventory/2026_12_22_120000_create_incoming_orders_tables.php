<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inventory: deliveries to receive. Procurement sends each ordered purchase order (event po.ordered); the location
 * receives the delivery here, counting good and defective units. Good units go into stock; the delivery is sent back to
 * Procurement (event delivery.received), which makes the goods received note (GRN).
 *
 * incoming_orders.id and incoming_order_lines.id are the Procurement purchase order and line ids, so the same event
 * twice changes nothing. deliveries.id is made here and sent to Procurement, which uses it as the receipt id.
 */
return new class extends Migration
{
    private function schema()
    {
        return Schema::connection('inventory');
    }

    public function up(): void
    {
        $s = $this->schema();
        $s->create('incoming_orders', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('po_number', 60);
            $t->string('supplier_name', 150);
            $t->uuid('location_ref');
            // open (waiting for goods), received (nothing more to come), closed (Procurement closed or cancelled it).
            $t->string('status', 20)->default('open');
            $t->timestamp('ordered_at')->nullable();
            $t->date('expected_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
            $t->index(['location_ref', 'status']);
        });
        $s->create('incoming_order_lines', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('incoming_order_id')->constrained('incoming_orders')->cascadeOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->noActionOnDelete();
            $t->unsignedInteger('ordered_qty');
            // Good units received so far. Defective units are still owed by the supplier.
            $t->unsignedInteger('received_qty')->default(0);
            $t->decimal('unit_cost', 14, 2);
            $t->timestamps();
        });
        $s->create('deliveries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('incoming_order_id')->constrained('incoming_orders')->noActionOnDelete();
            $t->uuid('location_ref');
            $t->string('supplier_document', 100);
            $t->timestamp('received_at')->index();
            $t->string('received_by', 150)->nullable();
            $t->timestamps();
        });
        $s->create('delivery_lines', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('delivery_id')->constrained('deliveries')->cascadeOnDelete();
            $t->foreignUuid('incoming_order_line_id')->constrained('incoming_order_lines')->noActionOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->noActionOnDelete();
            $t->unsignedInteger('good_qty');
            $t->unsignedInteger('defective_qty')->default(0);
            $t->string('defect_reason', 255)->nullable();
            $t->decimal('unit_cost', 14, 2);
            $t->timestamps();
            $t->unique(['delivery_id', 'incoming_order_line_id'], 'delivery_lines_delivery_line');
        });
    }

    public function down(): void
    {
        $s = $this->schema();
        foreach (['delivery_lines', 'deliveries', 'incoming_order_lines', 'incoming_orders'] as $name) {
            $s->dropIfExists($name);
        }
    }
};
