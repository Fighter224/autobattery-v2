<?php

namespace App\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use WeakReference;

/**
 * For a model whose records another system owns. They come from the owner's API for each page and are only held in memory
 * (connection "memory"), so a list can be searched, sorted and counted like a table. Nothing is saved.
 */
trait HeldInMemory
{
    /** @var array<string, WeakReference> table => the answer it was filled from */
    private static array $filledFrom = [];

    /** Fills the memory tables again when the owner's answer is a new one. */
    abstract protected static function readFromOwner(): void;

    public function getConnectionName()
    {
        return 'memory';
    }

    public function newModelQuery()
    {
        static::readFromOwner();

        return parent::newModelQuery();
    }

    /**
     * @param  Collection  $answer  what Refs gave: the same object until something changes
     * @param  callable(Blueprint): void  $columns
     * @param  callable(): iterable<array<string, mixed>>  $rows
     */
    protected static function hold(string $table, Collection $answer, callable $columns, callable $rows): void
    {
        $schema = Schema::connection('memory');
        if ((self::$filledFrom[$table] ?? null)?->get() === $answer && $schema->hasTable($table)) {
            return;
        }
        $rows = collect($rows());
        $schema->dropIfExists($table);
        $schema->create($table, $columns);
        foreach ($rows->chunk(200) as $some) {
            DB::connection('memory')->table($table)->insert($some->values()->all());
        }
        self::$filledFrom[$table] = WeakReference::create($answer);
    }
}
