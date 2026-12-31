<?php

namespace App\Link;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/** link_outbox, in every system except HQ: events waiting to be sent to another system (kept until the other system confirms). */
final class LinkTables
{
    public static function create(Builder $schema): void
    {
        $schema->create('link_outbox', function (Blueprint $t) {
            $t->id();
            $t->uuid('event_id')->unique();
            $t->string('destination', 30);
            $t->string('kind', 40);
            $t->string('record_id', 150);
            $t->unsignedInteger('version')->default(1);
            $t->json('payload');
            $t->string('status', 20)->default('pending');
            $t->unsignedInteger('attempts')->default(0);
            $t->timestamp('next_attempt_at')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->unique(['destination', 'kind', 'record_id', 'version'], 'link_outbox_identity');
            $t->index(['status', 'next_attempt_at']);
        });
    }

    public static function drop(Builder $schema): void
    {
        $schema->dropIfExists('link_outbox');
    }
}
