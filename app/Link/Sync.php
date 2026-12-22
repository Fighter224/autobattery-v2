<?php

namespace App\Link;

use App\Support\Systems;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Brings one system up to date: sends its waiting events, then copies the lists it uses from the others. */
final class Sync
{
    /** system => [source system, feed, entity type (null = staff logins)] */
    public const SUBSCRIPTIONS = [
        'hq' => [],
        'procurement' => [['hq', 'locations', 'location'], ['hq', 'staff', null], ['inventory', 'products', 'product'], ['hq', 'backup_schedule', 'backup_schedule']],
        'inventory' => [['hq', 'locations', 'location'], ['hq', 'staff', null], ['hq', 'backup_schedule', 'backup_schedule']],
        'sales' => [['hq', 'locations', 'location'], ['hq', 'staff', null], ['inventory', 'products', 'product'], ['hq', 'backup_schedule', 'backup_schedule']],
        'accounting' => [['hq', 'locations', 'location'], ['hq', 'staff', null], ['procurement', 'suppliers', 'supplier'], ['hq', 'backup_schedule', 'backup_schedule']],
    ];

    /** @return list<string> one line per step, for the screen or the console */
    public static function run(string $system): array
    {
        $report = [];
        if ($system === 'hq') {
            return $report; // HQ owns its lists and sends no events.
        }
        [$sent, $failed] = Outbox::send($system);
        if ($sent || $failed) {
            $report[] = "Sent $sent event(s)".($failed ? ", $failed could not be sent yet" : '');
        }

        foreach (self::SUBSCRIPTIONS[$system] as [$source, $feed, $entity]) {
            try {
                $records = Link::call($source, "feed.$feed")['records'] ?? [];
                $entity === null ? self::copyStaff($system, $records) : self::copyReferences($system, $source, $entity, $records);
                self::cursor($system, $source, $feed, null);
                $report[] = Systems::label($source)." $feed: ".count($records).' up to date';
            } catch (Throwable $e) {
                self::cursor($system, $source, $feed, $e->getMessage());
                $report[] = Systems::label($source)." $feed: not updated ({$e->getMessage()})";
            }
        }
        Refs::forget();

        return $report;
    }

    private static function copyReferences(string $system, string $source, string $entity, array $records): void
    {
        $db = DB::connection($system);
        $db->transaction(function () use ($db, $source, $entity, $records) {
            $ids = [];
            foreach ($records as $r) {
                $ids[] = $r['id'];
                $db->table('link_references')->updateOrInsert(['id' => $r['id']], [
                    'source' => $source, 'entity_type' => $entity, 'code' => $r['code'], 'name' => $r['name'],
                    'active' => (bool) $r['active'], 'payload' => json_encode($r['payload']), 'synced_at' => now(),
                ]);
            }
            // Copies made while the owner sent IDs in capitals (SQL Server) are the same records again: drop them.
            // (MySQL and SQL Server already see both as one ID.)
            $twins = $db->table('link_references')->where(['source' => $source, 'entity_type' => $entity])->pluck('id')
                ->filter(fn ($id) => $id !== strtolower($id) && in_array(strtolower($id), $ids, true));
            if ($twins->isNotEmpty() && in_array($db->getDriverName(), ['sqlite', 'pgsql'], true)) {
                $db->table('link_references')->whereIn('id', $twins->all())->delete();
            }
            // Records the owner no longer lists are kept (old documents still point to them) but switched off.
            $db->table('link_references')->where(['source' => $source, 'entity_type' => $entity])
                ->whereNotIn('id', $ids)->update(['active' => false]);
        });
    }

    /** HQ staff become logins here, matched by staff_uuid. Local logins without a staff_uuid are left alone. */
    private static function copyStaff(string $system, array $records): void
    {
        $db = DB::connection($system);
        $db->transaction(function () use ($db, $system, $records) {
            foreach ($records as $r) {
                self::copyStaffMember($system, $r);
            }
            $seen = array_column($records, 'id');
            $db->table('users')->whereNotNull('staff_uuid')->whereNotIn('staff_uuid', $seen ?: [''])->update(['active' => false]);
        });
    }

    /** Also used when an HQ account signs in (StaffLogins). */
    public static function copyStaffMember(string $system, array $r): void
    {
        $users = fn () => DB::connection($system)->table('users');
        $p = $r['payload'];
        $values = ['name' => $r['name'], 'email' => $p['email'], 'password' => $p['password'], 'role' => $p['role'],
            'is_admin' => (bool) $p['is_admin'], 'active' => (bool) $r['active'], 'location_ref' => $p['location_id'], 'updated_at' => now()];
        $existing = $users()->where('staff_uuid', $r['id'])->first() ?? $users()->where('email', $p['email'])->first();
        if ($existing) {
            $users()->where('id', $existing->id)->update($values + ['staff_uuid' => $r['id']]);
        } else {
            $users()->insert($values + ['staff_uuid' => $r['id'], 'created_at' => now()]);
        }
    }

    private static function cursor(string $system, string $source, string $feed, ?string $error): void
    {
        $values = $error === null
            ? ['last_success_at' => now(), 'last_error' => null, 'last_error_at' => null]
            : ['last_error' => mb_substr($error, 0, 1000), 'last_error_at' => now()];
        DB::connection($system)->table('link_cursors')->updateOrInsert(['source' => $source, 'feed' => $feed], $values + ['updated_at' => now()]);
    }
}
