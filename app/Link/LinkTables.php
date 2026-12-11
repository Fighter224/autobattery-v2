<?php

namespace App\Link;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/**
 * The three data-link tables every system except HQ keeps in its own database:
 * - link_references: copies of records owned by another system (locations, products, suppliers, receipts)
 * - link_cursors: when each list was last fetched, and the last error
 * - link_outbox: events waiting to be sent to another system (kept until the other system confirms)
 */
final class LinkTables
{
    public static function create(Builder $schema): void
    {
        $schema->create('link_references', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('source', 30);
            $t->string('entity_type', 40);
            $t->string('code', 150)->nullable();
            $t->string('name', 255);
            $t->boolean('active')->default(true);
            $t->json('payload');
            $t->timestamp('synced_at');
            $t->index(['source', 'entity_type', 'active']);
        });
        $schema->create('link_cursors', function (Blueprint $t) {
            $t->id();
            $t->string('source', 30);
            $t->string('feed', 40);
            $t->timestamp('last_success_at')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamp('last_error_at')->nullable();
            $t->timestamps();
            $t->unique(['source', 'feed']);
        });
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
        foreach (['link_outbox', 'link_cursors', 'link_references'] as $table) {
            $schema->dropIfExists($table);
        }
    }
}
