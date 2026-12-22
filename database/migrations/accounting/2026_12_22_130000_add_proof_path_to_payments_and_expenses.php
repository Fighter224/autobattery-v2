<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting: an optional picture of a supplier payment (transfer slip or cheque) and of an expense receipt. proof_path is
 * where the picture is kept on this computer, under storage/app/private/proofs; HQ keeps a copy.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['supplier_payments', 'operating_expenses'] as $table) {
            Schema::connection('accounting')->table($table, fn (Blueprint $t) => $t->string('proof_path', 150)->nullable());
        }
    }

    public function down(): void
    {
        foreach (['supplier_payments', 'operating_expenses'] as $table) {
            Schema::connection('accounting')->table($table, fn (Blueprint $t) => $t->dropColumn('proof_path'));
        }
    }
};
