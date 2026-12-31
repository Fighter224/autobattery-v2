<?php

namespace App\Support;

use App\Database\Triggers;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/** Runs a business action from a button: shows a green message, or the reason it was refused and keeps the form open. */
final class Act
{
    public static function run(callable $action, string $success): mixed
    {
        try {
            $result = $action();
        } catch (ValidationException $e) {
            Notification::make()->title('Not done')->body(implode(' ', Arr::flatten($e->errors())))->danger()->send();
            throw new Halt;
        } catch (QueryException $e) {
            $reason = self::refusal($e) ?? throw $e;
            Notification::make()->title('Not done')->body($reason)->danger()->send();
            throw new Halt;
        }
        Notification::make()->title($success)->success()->send();

        return $result;
    }

    /** What a protecting trigger said (App\Database\Triggers), or null when the database failed for another reason. */
    public static function refusal(QueryException $e): ?string
    {
        // Only the database's own message: the exception's text also has the SQL.
        return preg_match('/'.Triggers::MARK.'([^\r\n]+)/', (string) $e->getPrevious()?->getMessage(), $m) ? trim($m[1]) : null;
    }
}
