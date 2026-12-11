<?php

use App\Link\LinkTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting, version 2. Business tables on the ERD:
 * SUPPLIER_BILL, SUPPLIER_PAYMENT, OPERATING_EXPENSE.
 * supplier_ref and receipt_ref point to Procurement, location_ref to HQ
 * (other databases, so no foreign key). The expense category is a column (no lookup table).
 */
return new class extends Migration
{
    private function schema()
    {
        return Schema::connection('accounting');
    }

    public function up(): void
    {
        $s = $this->schema();
        $s->create('supplier_bills', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('bill_number', 80);
            $t->uuid('supplier_ref');
            $t->uuid('receipt_ref')->nullable();
            $t->date('bill_date');
            $t->date('due_date')->index();
            $t->decimal('amount', 14, 2);
            $t->decimal('paid_amount', 14, 2)->default(0);
            $t->enum('status', ['unpaid', 'partial', 'paid', 'void'])->default('unpaid');
            $t->unsignedBigInteger('recorded_by')->nullable();
            $t->timestamps();
            $t->unique(['supplier_ref', 'bill_number'], 'supplier_bills_supplier_number');
            $t->index('receipt_ref');
        });
        $s->create('supplier_payments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('supplier_bill_id')->constrained('supplier_bills')->noActionOnDelete();
            $t->decimal('amount', 14, 2);
            $t->enum('method', ['cash', 'cheque', 'transfer']);
            $t->string('reference_no', 80)->nullable();
            $t->date('paid_at');
            $t->unsignedBigInteger('recorded_by')->nullable();
            $t->timestamps();
        });
        $s->create('operating_expenses', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->enum('category', ['rent', 'utilities', 'salary', 'transport', 'maintenance', 'marketing', 'other']);
            $t->uuid('location_ref');
            $t->string('description', 255);
            $t->decimal('amount', 14, 2);
            $t->date('incurred_at')->index();
            $t->string('reference', 80)->nullable();
            $t->enum('status', ['submitted', 'approved', 'rejected'])->default('submitted');
            $t->unsignedBigInteger('submitted_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->text('rejection_reason')->nullable();
            $t->timestamps();
            $t->index(['location_ref', 'incurred_at']);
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
        foreach (['operating_expenses', 'supplier_payments', 'supplier_bills'] as $name) {
            $s->dropIfExists($name);
        }
    }
};
