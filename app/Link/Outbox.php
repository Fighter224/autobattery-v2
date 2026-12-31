<?php

namespace App\Link;

use App\Support\Proofs;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Events for another system are first saved in the sender's own database (link_outbox), in the same
 * transaction as the business change, then sent. If the other system is offline nothing is lost:
 * the event stays pending and is retried by "Check again" on the dashboard or the scheduled sync.
 */
final class Outbox
{
    public static function add(string $from, string $to, string $kind, string $recordId, array $payload): void
    {
        $db = DB::connection($from);
        $version = (int) $db->table('link_outbox')->where(['destination' => $to, 'kind' => $kind, 'record_id' => $recordId])->max('version') + 1;
        $db->table('link_outbox')->insert([
            'event_id' => (string) Str::uuid(), 'destination' => $to, 'kind' => $kind, 'record_id' => $recordId,
            'version' => $version, 'payload' => json_encode($payload), 'status' => 'pending', 'attempts' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // Try to deliver straight away once the business change is saved.
        $db->afterCommit(fn () => self::send($from));
    }

    /**
     * Adds to an event of this kind that has not been sent yet, or starts one. It is sent a minute after the first addition, by the
     * scheduled sync, so several changes made together arrive as one event. $payload gets what is waiting and returns the new payload.
     */
    public static function addTo(string $from, string $to, string $kind, string $recordId, callable $payload): void
    {
        $db = DB::connection($from);
        $same = ['destination' => $to, 'kind' => $kind, 'record_id' => $recordId];
        $waiting = $db->table('link_outbox')->where($same)->where('status', 'pending')->orderByDesc('id')->lockForUpdate()->first();
        if ($waiting) {
            $db->table('link_outbox')->where('id', $waiting->id)->update(['payload' => json_encode($payload(json_decode($waiting->payload, true))), 'updated_at' => now()]);

            return;
        }
        $db->table('link_outbox')->insert($same + ['event_id' => (string) Str::uuid(), 'version' => (int) $db->table('link_outbox')->where($same)->max('version') + 1,
            'payload' => json_encode($payload([])), 'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now()->addMinute(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Sends every event that is due. Returns [sent, failed]. */
    public static function send(string $from): array
    {
        $db = DB::connection($from);
        $sent = $failed = 0;
        $due = $db->table('link_outbox')->whereIn('status', ['pending', 'failed'])
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id')->limit(200)->get();

        foreach ($due as $event) {
            try {
                Link::call($event->destination, 'event', [
                    'event_id' => $event->event_id, 'kind' => $event->kind, 'record_id' => $event->record_id,
                    'from' => $from, 'payload' => Proofs::attach($event->kind, json_decode($event->payload, true)), // a picture is read from its file now
                ]);
                $db->table('link_outbox')->where('id', $event->id)->update([
                    'status' => 'sent', 'sent_at' => now(), 'last_error' => null, 'attempts' => $event->attempts + 1, 'updated_at' => now(),
                ]);
                $sent++;
            } catch (Throwable $e) {
                $attempts = $event->attempts + 1;
                $db->table('link_outbox')->where('id', $event->id)->update([
                    'status' => 'failed', 'attempts' => $attempts, 'last_error' => mb_substr($e->getMessage(), 0, 1000),
                    // Wait 1, 2, 4 ... minutes between tries, at most an hour.
                    'next_attempt_at' => now()->addMinutes(min(2 ** ($attempts - 1), 60)), 'updated_at' => now(),
                ]);
                $failed++;
            }
        }

        return [$sent, $failed];
    }

    public static function waiting(string $from): int
    {
        return DB::connection($from)->table('link_outbox')->whereIn('status', ['pending', 'failed'])->count();
    }
}
