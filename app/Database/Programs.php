<?php

namespace App\Database;

use Illuminate\Support\Facades\DB;

/** Everything a system's database does by itself: its triggers and its stored procedure. */
final class Programs
{
    /** Safe to run again: replaces what is there with this version. */
    public static function install(string $system): void
    {
        Triggers::create(DB::connection($system), $system);
        Procedures::create(DB::connection($system), $system);
    }

    public static function remove(string $system): void
    {
        Triggers::drop(DB::connection($system), $system);
        Procedures::drop(DB::connection($system), $system);
    }
}
