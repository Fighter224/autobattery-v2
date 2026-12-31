<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchase orders are Procurement's, so Inventory keeps no copy: incoming_orders and incoming_order_lines go, and the deliveries
 * point to Procurement's order and its lines (the ids were already the same). Deliveries and their lines stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('inventory');
        $all = $s->getConnection()->pretending(); // scripts/build-sql.php has no database to look in: every step is needed there
        // Each step can be run again: MySQL does not undo the first ones when a later one fails.
        foreach (['deliveries' => ['incoming_order_id', 'purchase_order_ref'], 'delivery_lines' => ['incoming_order_line_id', 'purchase_order_line_ref']] as $table => [$old, $new]) {
            if (! $all && ! $s->hasColumn($table, $old)) {
                continue;
            }
            if ($all || collect($s->getForeignKeys($table))->contains(fn (array $key) => $key['columns'] === [$old])) {
                $s->table($table, fn (Blueprint $t) => $t->dropForeign([$old]));
            }
            // Laravel looks at the column to rename it on older MySQL and MariaDB (XAMPP); the script has none to look at.
            $all && $s->getConnection()->getDriverName() === 'mysql'
                ? $s->getConnection()->statement("alter table `$table` change `$old` `$new` char(36) not null")
                : $s->table($table, fn (Blueprint $t) => $t->renameColumn($old, $new));
        }
        if ($all || ! $s->hasIndex('deliveries', 'deliveries_purchase_order_ref_index')) {
            $s->table('deliveries', fn (Blueprint $t) => $t->index('purchase_order_ref'));
        }
        if ($all || ! $s->hasIndex('delivery_lines', 'delivery_lines_purchase_order_line_ref_index')) {
            $s->table('delivery_lines', fn (Blueprint $t) => $t->index('purchase_order_line_ref'));
        }
        $s->dropIfExists('incoming_order_lines');
        $s->dropIfExists('incoming_orders');
    }

    public function down(): void
    {
        throw new RuntimeException('The copied tables cannot be brought back. Restore a backup made by the earlier version with that version.');
    }
};
