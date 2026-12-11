<?php

use App\Link\LinkTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inventory, version 2. Business tables on the ERD:
 * PRODUCT, STOCK_BALANCE, STOCK_MOVEMENT, TRANSFER, TRANSFER_LINE.
 * Brand, series and size are columns on PRODUCT (no lookup tables).
 * location_ref columns point to HQ locations (another database, so no foreign key).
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
        $s->create('products', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('sku', 60)->unique();
            $t->string('name', 150);
            $t->string('brand', 80);
            $t->string('series', 80)->nullable();
            $t->string('size', 40);
            $t->text('description')->nullable();
            $t->decimal('selling_price', 14, 2)->default(0);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->index(['brand', 'size']);
        });
        $s->create('stock_balances', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('location_ref');
            $t->foreignUuid('product_id')->constrained('products')->noActionOnDelete();
            $t->integer('on_hand')->default(0);
            $t->decimal('avg_cost', 14, 4)->default(0);
            $t->unsignedInteger('reorder_level')->default(0);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['location_ref', 'product_id'], 'stock_balance_location_product');
        });
        $s->create('transfers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('transfer_number', 60)->unique();
            $t->uuid('source_location_ref');
            $t->uuid('destination_location_ref');
            $t->enum('status', ['requested', 'approved', 'dispatched', 'received', 'closed', 'cancelled'])->default('requested');
            $t->text('reason')->nullable();
            $t->timestamp('requested_at')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('dispatched_at')->nullable();
            $t->string('dispatched_by', 150)->nullable();
            $t->timestamp('received_at')->nullable();
            $t->string('received_by', 150)->nullable();
            $t->string('shortage_reason', 500)->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
            $t->index('source_location_ref');
            $t->index('destination_location_ref');
        });
        $s->create('transfer_lines', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('transfer_id')->constrained('transfers')->cascadeOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->noActionOnDelete();
            $t->unsignedInteger('requested_qty')->default(0);
            $t->unsignedInteger('dispatched_qty')->default(0);
            $t->unsignedInteger('received_qty')->default(0);
            $t->timestamps();
            $t->unique(['transfer_id', 'product_id'], 'transfer_lines_transfer_product');
        });
        // Every change to stock. Goods received from Procurement and items sold by Sales arrive here
        // with source_system and source_ref, so the same event is never counted twice.
        $s->create('stock_movements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('location_ref');
            $t->foreignUuid('product_id')->constrained('products')->noActionOnDelete();
            $t->foreignUuid('transfer_id')->nullable()->constrained('transfers')->noActionOnDelete();
            $t->enum('movement_type', ['receipt', 'sale', 'transfer_out', 'transfer_in', 'adjustment', 'return']);
            $t->integer('quantity');
            $t->decimal('unit_cost', 14, 4)->nullable();
            $t->string('source_system', 30)->nullable();
            $t->string('source_ref', 150);
            $t->string('reference_label', 120)->nullable();
            $t->timestamp('occurred_at')->index();
            $t->string('recorded_by', 150)->nullable();
            $t->timestamps();
            $t->unique(['location_ref', 'product_id', 'movement_type', 'source_ref'], 'stock_movement_identity');
            $t->index(['created_at', 'id'], 'stock_movement_feed');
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
        foreach (['stock_movements', 'transfer_lines', 'transfers', 'stock_balances', 'products'] as $name) {
            $s->dropIfExists($name);
        }
    }
};
