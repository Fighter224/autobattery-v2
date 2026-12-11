<?php

use App\Link\LinkTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Procurement, version 2. Business tables on the ERD:
 * SUPPLIER, PURCHASE_ORDER, PURCHASE_ORDER_LINE, RECEIPT.
 * location_ref points to an HQ location and product_ref to an Inventory product (other databases, so no foreign key).
 */
return new class extends Migration
{
    private function schema()
    {
        return Schema::connection('procurement');
    }

    public function up(): void
    {
        $s = $this->schema();
        $s->create('suppliers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 150)->unique();
            $t->string('contact', 255)->nullable();
            $t->string('phone', 40)->nullable();
            $t->string('email', 150)->nullable();
            $t->unsignedSmallInteger('payment_terms_days')->nullable();
            $t->unsignedSmallInteger('lead_time_days')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        $s->create('purchase_orders', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('po_number', 60)->unique();
            $t->foreignUuid('supplier_id')->constrained('suppliers')->noActionOnDelete();
            $t->uuid('location_ref');
            $t->enum('status', ['draft', 'ordered', 'partially_received', 'received', 'closed', 'cancelled'])->default('draft');
            $t->timestamp('ordered_at')->nullable();
            $t->date('expected_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->string('closed_reason', 500)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index('location_ref');
        });
        $s->create('purchase_order_lines', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $t->uuid('product_ref');
            $t->unsignedInteger('ordered_qty');
            $t->unsignedInteger('received_qty')->default(0);
            $t->decimal('unit_cost', 14, 2);
            $t->timestamps();
            $t->unique(['purchase_order_id', 'product_ref'], 'po_lines_order_product');
        });
        // One delivery from the supplier, to the location on its purchase order. What arrived per product is written to purchase_order_lines.received_qty
        // and sent to Inventory as stock movements.
        $s->create('receipts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('receipt_number', 60)->unique();
            $t->foreignUuid('purchase_order_id')->constrained('purchase_orders')->noActionOnDelete();
            $t->string('supplier_document', 100);
            $t->decimal('total_cost', 14, 2)->default(0);
            $t->enum('status', ['posted', 'cancelled'])->default('posted');
            $t->timestamp('received_at')->index();
            $t->unsignedBigInteger('received_by')->nullable();
            $t->timestamps();
        });

        // Copy of the HQ staff login: the location the staff member works at.
        $s->table('users', fn (Blueprint $t) => $t->uuid('location_ref')->nullable());

        LinkTables::create($s);
    }

    public function down(): void
    {
        $s = $this->schema();
        LinkTables::drop($s);
        $s->table('users', fn (Blueprint $t) => $t->dropColumn('location_ref'));
        foreach (['receipts', 'purchase_order_lines', 'purchase_orders', 'suppliers'] as $name) {
            $s->dropIfExists($name);
        }
    }
};
