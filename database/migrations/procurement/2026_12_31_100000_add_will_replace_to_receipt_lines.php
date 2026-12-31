<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Procurement: whether the supplier will replace the defective units of a delivery. If not, they are no longer waited for
 * and the order can finish without them. Defects recorded before this column count as "will replace", as they always did.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('procurement')->table('receipt_lines', fn (Blueprint $t) => $t->boolean('will_replace')->default(true));
    }

    public function down(): void
    {
        Schema::connection('procurement')->table('receipt_lines', fn (Blueprint $t) => $t->dropColumn('will_replace'));
    }
};
