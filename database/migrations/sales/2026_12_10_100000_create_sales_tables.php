<?php

use App\Link\LinkTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales, version 2. Business tables on the ERD:
 * CUSTOMER, VEHICLE, INVOICE, INVOICE_ITEM, PAYMENT, WARRANTY.
 * Car brand and model are columns on VEHICLE (no lookup tables). Products come from Inventory:
 * invoice_items.product_ref points to an Inventory product and keeps a copy of its SKU and name.
 */
return new class extends Migration
{
    private function schema()
    {
        return Schema::connection('sales');
    }

    public function up(): void
    {
        $s = $this->schema();
        $s->create('customers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 150);
            $t->string('ic_no', 20)->nullable()->index();
            $t->string('phone', 40)->nullable();
            $t->string('email', 255)->nullable();
            $t->text('notes')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        $s->create('vehicles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->constrained('customers')->noActionOnDelete();
            $t->string('plate_number', 30)->unique();
            $t->string('car_brand', 80);
            $t->string('car_model', 80);
            $t->unsignedSmallInteger('year')->nullable();
            $t->text('notes')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        // A warranty plan, e.g. "Amaron 18 months". Each invoice item can carry one.
        $s->create('warranties', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 150)->unique();
            $t->string('battery_brand', 80);
            $t->unsignedInteger('duration_months');
            $t->unsignedInteger('max_mileage_km')->nullable();
            $t->text('terms');
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        $s->create('invoices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('invoice_number', 60)->unique();
            $t->foreignUuid('customer_id')->constrained('customers')->noActionOnDelete();
            $t->foreignUuid('vehicle_id')->nullable()->constrained('vehicles')->noActionOnDelete();
            $t->uuid('location_ref');
            $t->enum('status', ['draft', 'issued', 'completed', 'cancelled'])->default('draft');
            $t->decimal('subtotal', 14, 2)->default(0);
            $t->decimal('discount_total', 14, 2)->default(0);
            $t->decimal('net_total', 14, 2)->default(0);
            $t->decimal('paid_total', 14, 2)->default(0);
            $t->enum('payment_status', ['unpaid', 'partial', 'paid'])->default('unpaid');
            $t->text('notes')->nullable();
            $t->timestamp('issued_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            // Each branch's sales by date, and all sales by status and date (dashboards and reports).
            $t->index(['location_ref', 'issued_at']);
            $t->index(['status', 'issued_at']);
        });
        $s->create('invoice_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $t->uuid('product_ref');
            $t->string('sku', 60);
            $t->string('description', 150);
            $t->foreignUuid('warranty_id')->nullable()->constrained('warranties')->noActionOnDelete();
            $t->unsignedInteger('quantity');
            $t->decimal('unit_price', 14, 2);
            $t->decimal('discount', 14, 2)->default(0);
            $t->decimal('net_amount', 14, 2);
            $t->date('warranty_expires_at')->nullable();
            $t->timestamps();
            $t->index('product_ref');
        });
        $s->create('payments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('invoice_id')->constrained('invoices')->noActionOnDelete();
            $t->decimal('amount', 14, 2);
            $t->enum('method', ['cash', 'card', 'transfer', 'ewallet']);
            $t->string('reference_no', 100)->nullable();
            $t->decimal('tendered', 14, 2)->nullable();
            $t->timestamp('paid_at')->index();
            $t->unsignedBigInteger('recorded_by')->nullable();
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
        foreach (['payments', 'invoice_items', 'invoices', 'warranties', 'vehicles', 'customers'] as $name) {
            $s->dropIfExists($name);
        }
    }
};
