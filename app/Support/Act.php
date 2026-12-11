<?php

namespace App\Support;

use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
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
        }
        Notification::make()->title($success)->success()->send();

        return $result;
    }
}
