<?php

use App\Database\Programs;
use Illuminate\Database\Migrations\Migration;

/** The triggers and stored procedure of this system: see App\Database\Triggers and App\Database\Procedures. No table changes. */
return new class extends Migration
{
    public function up(): void
    {
        Programs::install('procurement');
    }

    public function down(): void
    {
        Programs::remove('procurement');
    }
};
