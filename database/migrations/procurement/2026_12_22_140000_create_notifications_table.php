<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Procurement: the messages in the bell at the top of the screen (Laravel's standard notifications table).
 * notifiable_* points to the user in this system's users table. data is JSON (the title, text and link), so PostgreSQL
 * and the others can search it. Messages older than 30 days are deleted by autobattery:notify-daily.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('procurement')->create('notifications', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('type');
            $t->morphs('notifiable');
            $t->json('data');
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::connection('procurement')->dropIfExists('notifications');
    }
};
