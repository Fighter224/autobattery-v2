<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Procurement: goods received notes (GRN) come from Inventory, which receives the delivery and counts good and defective units.
 * receipts.id is the Inventory delivery id, so the same delivery is never recorded twice.
 * receipt_lines: what arrived per purchase order line. product_ref points to an Inventory product (other database, so no foreign key).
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
        $s->table('receipts', function (Blueprint $t) {
            // total_cost is the value of the good units; defective_cost the value of the defective ones (not paid, sent back).
            $t->decimal('defective_cost', 14, 2)->default(0);
            // The Inventory staff member who received it (received_by is a Procurement login, so it stays empty for these).
            $t->string('received_by_name', 150)->nullable();
        });
        $s->create('receipt_lines', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('receipt_id')->constrained('receipts')->cascadeOnDelete();
            $t->foreignUuid('purchase_order_line_id')->constrained('purchase_order_lines')->noActionOnDelete();
            $t->uuid('product_ref');
            $t->unsignedInteger('good_qty');
            $t->unsignedInteger('defective_qty')->default(0);
            $t->string('defect_reason', 255)->nullable();
            $t->decimal('unit_cost', 14, 2);
            $t->timestamps();
            $t->unique(['receipt_id', 'purchase_order_line_id'], 'receipt_lines_receipt_line');
        });
    }

    public function down(): void
    {
        $s = $this->schema();
        $s->dropIfExists('receipt_lines');
        $s->table('receipts', fn (Blueprint $t) => $t->dropColumn(['defective_cost', 'received_by_name']));
    }
};
