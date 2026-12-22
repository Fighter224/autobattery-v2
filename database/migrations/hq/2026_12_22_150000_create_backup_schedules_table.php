<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HQ. BACKUP_SCHEDULE: when each system backs itself up and how long HQ keeps the files. One row per system, plus the
 * default row (system '*') that every system follows unless it has times of its own. Shared with the systems by the link.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('hq')->create('backup_schedules', function (Blueprint $t) {
            $t->id();
            $t->string('system', 20)->unique(); // procurement, inventory, sales, accounting, hq, or * for the default
            $t->text('times'); // JSON list of 1 to 4 times of day, "HH:MM", sorted
            $t->unsignedSmallInteger('keep_days')->default(7);
            $t->boolean('uses_default')->default(true);
            $t->string('updated_by', 150)->nullable();
            $t->timestamps();
        });

        // Once a day at 13:00, kept for 7 days.
        $now = now();
        foreach (['*', 'hq', 'procurement', 'inventory', 'sales', 'accounting'] as $system) {
            DB::connection('hq')->table('backup_schedules')->insert([
                'system' => $system, 'times' => json_encode(['13:00']), 'keep_days' => 7, 'uses_default' => $system !== '*',
                'updated_by' => null, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::connection('hq')->dropIfExists('backup_schedules');
    }
};
