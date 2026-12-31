<?php

namespace App\Link;

/** Sends a system's waiting events. Nothing is copied from the others: their records are asked for when needed (see Refs). */
final class Sync
{
    /** @return list<string> one line per step, for the screen or the console */
    public static function run(string $system): array
    {
        Refs::forget();
        if ($system === 'hq') {
            return []; // HQ sends no events.
        }
        [$sent, $failed] = Outbox::send($system);

        return $sent || $failed ? ["Sent $sent event(s)".($failed ? ", $failed could not be sent yet" : '')] : [];
    }
}
