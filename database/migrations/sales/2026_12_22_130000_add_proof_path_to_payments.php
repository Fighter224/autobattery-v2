<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales: a picture of the payment (e-wallet screenshot, transfer receipt, card slip). proof_path is where the picture is
 * kept on this computer, under storage/app/private/proofs; HQ keeps a copy. Empty for cash and for payments made before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sales')->table('payments', fn (Blueprint $t) => $t->string('proof_path', 150)->nullable());
    }

    public function down(): void
    {
        Schema::connection('sales')->table('payments', fn (Blueprint $t) => $t->dropColumn('proof_path'));
    }
};
