<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Procurement: the supplier price list. Which batteries each supplier sells and at what cost.
 * A purchase order line takes its unit cost from here. product_ref points to an Inventory product (other database, so no foreign key).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('procurement')->create('supplier_products', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $t->uuid('product_ref');
            $t->decimal('unit_cost', 14, 2);
            $t->boolean('active')->default(true);
            $t->timestamp('price_changed_at')->nullable();
            $t->timestamps();
            $t->unique(['supplier_id', 'product_ref'], 'supplier_products_supplier_product');
            $t->index('product_ref');
        });
    }

    public function down(): void
    {
        Schema::connection('procurement')->dropIfExists('supplier_products');
    }
};
