<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HQ. Business tables: LOCATION, USER.
 * HQ owns the list of locations and the staff logins; the other systems copy them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('hq')->create('locations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('code', 40)->unique();
            $t->string('name', 150);
            $t->enum('location_type', ['headquarters', 'warehouse', 'branch']);
            $t->string('city', 100)->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        // USER: the staff member's login, role and the location they work at.
        Schema::connection('hq')->table('users', function (Blueprint $t) {
            $t->foreignUuid('location_id')->nullable()->constrained('locations')->noActionOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection('hq')->table('users', function (Blueprint $t) {
            $t->dropConstrainedForeignId('location_id');
        });
        Schema::connection('hq')->dropIfExists('locations');
    }
};
