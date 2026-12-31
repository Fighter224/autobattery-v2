<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Two people can press the same button at the same moment, each with the record as it was when they opened it. Reading it again
 * with a lock makes the second one wait for the first, and then see what the first one did.
 */
final class Locked
{
    /** Call inside a transaction. Gives $record the values saved now and holds it until the transaction ends. */
    public static function fresh(Model $record): void
    {
        $now = $record->newQuery()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
        $record->setRawAttributes($now->getAttributes(), true);
    }
}
