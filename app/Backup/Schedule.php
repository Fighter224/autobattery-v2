<?php

namespace App\Backup;

use App\Link\LinkReference;
use App\Support\Systems;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * When each system backs itself up, and how many days HQ keeps the files. Set at HQ (table backup_schedules) and
 * shared with the other systems through the link, as entity 'backup_schedule' in their link_references.
 * Times are times of day in the app's timezone (config app.timezone).
 */
final class Schedule
{
    public const DEFAULT = '*';

    public const ENTITY = 'backup_schedule';

    public const MAX_TIMES = 4;

    public const MAX_KEEP_DAYS = 90;

    /** Used until a system has heard from HQ, and when a file has no schedule to go by. */
    public const FALLBACK_KEEP_DAYS = 7;

    /** HQ: the saved rows, the default first. @return array<string, array{times: list<string>, keep_days: int, uses_default: bool, updated_by: ?string, updated_at: ?string}> */
    public static function rows(): array
    {
        $rows = [];
        foreach (DB::connection('hq')->table('backup_schedules')->get() as $r) {
            $rows[$r->system] = ['times' => self::decode($r->times), 'keep_days' => (int) $r->keep_days, 'uses_default' => (bool) $r->uses_default,
                'updated_by' => $r->updated_by, 'updated_at' => $r->updated_at];
        }
        $default = $rows[self::DEFAULT] ?? ['times' => [], 'keep_days' => self::FALLBACK_KEEP_DAYS, 'uses_default' => false, 'updated_by' => null, 'updated_at' => null];
        $default['times'] = $default['times'] ?: ['13:00'];

        $out = [self::DEFAULT => $default];
        foreach (Systems::ALL as $system) {
            $out[$system] = $rows[$system] ?? ['uses_default' => true] + $default;
            if ($out[$system]['times'] === []) {
                $out[$system] = ['uses_default' => true] + $default; // a damaged row: follow the default
            }
        }

        return $out;
    }

    /** HQ: what one system follows, its own times or the default. @return array{times: list<string>, keep_days: int, own: bool} */
    public static function atHq(string $system): array
    {
        $rows = self::rows();
        $row = $rows[$system]['uses_default'] ? $rows[self::DEFAULT] : $rows[$system];

        return ['times' => $row['times'], 'keep_days' => $row['keep_days'], 'own' => ! $rows[$system]['uses_default']];
    }

    /**
     * The schedule this system follows: HQ reads its own table, the others the copy HQ sent them. Null when it is not
     * known yet (HQ never reached), so backups fall back to once a day.
     *
     * @return ?array{times: list<string>, keep_days: int, own: bool}
     */
    public static function of(string $system): ?array
    {
        try {
            if ($system === 'hq') {
                return self::atHq('hq');
            }
            $ref = LinkReference::on($system)->where('source', 'hq')->where('entity_type', self::ENTITY)
                ->where('code', $system)->where('active', true)->first();
        } catch (Throwable) {
            return null; // table not there yet
        }
        $times = $ref ? self::decode(json_encode($ref->payload['times'] ?? [])) : [];

        return $times === [] ? null : ['times' => $times, 'keep_days' => self::keepDays($ref->payload['keep_days'] ?? null), 'own' => (bool) ($ref->payload['own'] ?? false)];
    }

    /** Days HQ keeps this system's backups. */
    public static function keepDaysAtHq(string $system): int
    {
        try {
            return self::atHq($system)['keep_days'];
        } catch (Throwable) {
            return self::FALLBACK_KEEP_DAYS;
        }
    }

    /**
     * HQ: saves the default and each system's own times (null = follows the default).
     *
     * @param  array{times: list<string>, keep_days: int}  $default
     * @param  array<string, ?array{times: list<string>, keep_days: int}>  $own
     */
    public static function save(array $default, array $own, string $by): void
    {
        $rows = [self::DEFAULT => self::check($default) + ['uses_default' => false]];
        foreach (Systems::ALL as $system) {
            $mine = $own[$system] ?? null;
            $rows[$system] = $mine === null ? ['uses_default' => true] + $rows[self::DEFAULT] : self::check($mine) + ['uses_default' => false];
        }
        DB::connection('hq')->transaction(function () use ($rows, $by) {
            $table = fn () => DB::connection('hq')->table('backup_schedules');
            foreach ($rows as $system => $row) {
                $values = ['times' => json_encode($row['times']), 'keep_days' => $row['keep_days'], 'uses_default' => $row['uses_default'],
                    'updated_by' => mb_substr($by, 0, 150), 'updated_at' => now()];
                $table()->where('system', $system)->exists()
                    ? $table()->where('system', $system)->update($values)
                    : $table()->insert($values + ['system' => $system, 'created_at' => now()]);
            }
        });
    }

    /** 1 to 4 different times "HH:MM", sorted. @return list<string> */
    public static function cleanTimes(array $times): array
    {
        $clean = [];
        foreach ($times as $time) {
            $time = trim((string) $time);
            if ($time === '') {
                continue;
            }
            if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(:\d\d)?$/', $time, $m) !== 1) {
                throw new InvalidArgumentException("\"$time\" is not a time of day.");
            }
            $clean[] = sprintf('%02d:%s', $m[1], $m[2]);
        }
        if (count($clean) !== count(array_unique($clean))) {
            throw new InvalidArgumentException('Each backup time must be different.');
        }
        if ($clean === [] || count($clean) > self::MAX_TIMES) {
            throw new InvalidArgumentException('Choose 1 to '.self::MAX_TIMES.' backup times a day.');
        }
        sort($clean);

        return $clean;
    }

    /** The latest backup time that has passed: today's, or yesterday's last one when none has passed yet today. */
    public static function lastSlot(array $times, ?Carbon $at = null): Carbon
    {
        $at = ($at ?? now())->copy()->setTimezone(config('app.timezone'));
        $passed = array_filter(array_map(fn ($t) => $at->copy()->setTimeFromTimeString($t)->startOfMinute(), $times), fn (Carbon $slot) => $slot->lte($at));

        return $passed ? max($passed) : $at->copy()->subDay()->setTimeFromTimeString(max($times))->startOfMinute();
    }

    /** The next backup time after $at. */
    public static function nextSlot(array $times, ?Carbon $at = null): Carbon
    {
        $at = ($at ?? now())->copy()->setTimezone(config('app.timezone'));
        $coming = array_filter(array_map(fn ($t) => $at->copy()->setTimeFromTimeString($t)->startOfMinute(), $times), fn (Carbon $slot) => $slot->gt($at));

        return $coming ? min($coming) : $at->copy()->addDay()->setTimeFromTimeString(min($times))->startOfMinute();
    }

    /** "daily at 09:00 and 13:00" */
    public static function describe(array $times): string
    {
        $last = array_pop($times);

        return 'daily at '.($times ? implode(', ', $times).' and ' : '').$last;
    }

    /** HQ's feed: one record for each other system, with the schedule it follows. */
    public static function feed(): array
    {
        return array_values(array_map(function (string $system) {
            $s = self::atHq($system);

            return ['id' => Uuid::uuid5(Uuid::NAMESPACE_URL, 'autobattery:backup-schedule:'.$system)->toString(), 'code' => $system,
                'name' => 'Backup schedule of '.Systems::label($system), 'active' => true,
                'payload' => ['times' => $s['times'], 'keep_days' => $s['keep_days'], 'own' => $s['own']]];
        }, array_values(array_diff(Systems::ALL, ['hq']))));
    }

    /** @return array{times: list<string>, keep_days: int} */
    private static function check(array $row): array
    {
        $days = (int) ($row['keep_days'] ?? 0);
        if ($days < 1 || $days > self::MAX_KEEP_DAYS) {
            throw new InvalidArgumentException('Keep backups for 1 to '.self::MAX_KEEP_DAYS.' days.');
        }

        return ['times' => self::cleanTimes((array) ($row['times'] ?? [])), 'keep_days' => $days];
    }

    private static function keepDays(mixed $days): int
    {
        $days = (int) $days;

        return $days >= 1 && $days <= self::MAX_KEEP_DAYS ? $days : self::FALLBACK_KEEP_DAYS;
    }

    /** @return list<string> */
    private static function decode(?string $json): array
    {
        try {
            return self::cleanTimes((array) json_decode((string) $json, true));
        } catch (InvalidArgumentException) {
            return [];
        }
    }
}
