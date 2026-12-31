<?php

use App\Support\DropCopies;
use Illuminate\Database\Migrations\Migration;

/** No copied data: users belong to HQ, and lists of other systems are read from their owner's API. See App\Support\DropCopies. */
return new class extends Migration
{
    public function up(): void
    {
        DropCopies::from('procurement');
    }

    public function down(): void
    {
        throw new RuntimeException('The copied tables cannot be brought back. Restore a backup made by the earlier version with that version.');
    }
};
