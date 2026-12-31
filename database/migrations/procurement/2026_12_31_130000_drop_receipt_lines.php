<?php

use App\Support\DropCopies;
use Illuminate\Database\Migrations\Migration;

/** What was in a delivery is Inventory's (delivery_lines), so Procurement keeps no copy. The receipts (GRN) stay as they are. */
return new class extends Migration
{
    public function up(): void
    {
        DropCopies::receiptLines();
    }

    public function down(): void
    {
        throw new RuntimeException('The copied table cannot be brought back. Restore a backup made by the earlier version with that version.');
    }
};
