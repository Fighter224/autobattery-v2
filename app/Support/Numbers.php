<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;

/** Document numbers such as PO-261210-001: prefix, date, and a counter for that day. */
final class Numbers
{
    /** @param class-string<Model> $model */
    public static function next(string $model, string $column, string $prefix): string
    {
        $stem = $prefix.'-'.now()->format('ymd').'-';
        $last = $model::query()->where($column, 'like', $stem.'%')->orderByDesc($column)->value($column);
        $n = $last ? (int) substr($last, strlen($stem)) + 1 : 1;

        return $stem.str_pad((string) $n, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Creates a record with the next number. Two counters (two branches, two cashiers) may pick the same number at the
     * same moment; the unique index refuses the second one, which then simply takes the next number.
     *
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @return T
     */
    public static function create(string $model, string $column, string $prefix, array $attributes): Model
    {
        $connection = (new $model)->getConnection();
        for ($try = 1; ; $try++) {
            try {
                // A savepoint, so a refused number does not undo the rest of the caller's transaction.
                return $connection->transaction(fn () => $model::create([$column => self::next($model, $column, $prefix)] + $attributes));
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= 5) {
                    throw $e;
                }
            }
        }
    }

    public static function money(float|string|null $amount): string
    {
        return 'RM '.number_format((float) $amount, 2);
    }
}
