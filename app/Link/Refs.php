<?php

namespace App\Link;

use App\Models\Logins\StaffMember;
use App\Support\Staff;
use App\Support\Systems;
use Illuminate\Support\Collection;

/**
 * Records owned by another system, asked from the owner's API when a page needs them. Nothing is saved in this system's
 * database: an answer is kept in memory until the page is finished, so one page asks each owner only once.
 * When the owner is off, lists are empty and names read "HQ is offline"; this system's own data still shows.
 */
final class Refs
{
    /** entity => [the system that owns it, its feed] */
    private const SOURCE = [
        'location' => ['hq', 'locations'], 'staff' => ['hq', 'staff'], 'backup_schedule' => ['hq', 'backup_schedule'],
        'product' => ['inventory', 'products'], 'supplier' => ['procurement', 'suppliers'], 'cost' => ['procurement', 'costs'],
        'order' => ['procurement', 'orders'], 'defect' => ['inventory', 'defects'],
        'receipt' => ['procurement', 'receipts'], 'delivery' => ['inventory', 'deliveries'],
    ];

    /** Asked for by id: there are too many for a list. */
    private const BY_ID = ['receipt', 'delivery'];

    /** What each system asks from the others. */
    public const USES = [
        'procurement' => ['location', 'staff', 'product', 'defect'],
        'inventory' => ['location', 'staff', 'cost', 'order'],
        'sales' => ['location', 'staff', 'product'],
        'accounting' => ['location', 'staff', 'supplier'],
    ];

    /** @var array<string, Collection<string, Ref>> */
    private static array $lists = [];

    /** @var array<string, array<string, ?Ref>> entity => id => record, for BY_ID */
    private static array $byId = [];

    /** @var array<string, LinkUnavailable> owners that did not answer: not tried again for the same page */
    private static array $off = [];

    /** Above 0 while this system answers another one (see name()). */
    private static int $answering = 0;

    public static function owner(string $entity): string
    {
        return self::SOURCE[$entity][0];
    }

    /** Every record, by id. Throws LinkUnavailable when the owner is off. @return Collection<string, Ref> */
    public static function fetch(string $entity): Collection
    {
        self::forgetWhenSettingsChange();

        return self::$lists[$entity] ??= collect(self::ask($entity))->map(Ref::from(...))->keyBy(fn (Ref $r) => strtolower($r->id));
    }

    /** Every record, by id; empty when the owner is off, except the branch of the person signed in, which HQ gave at sign-in. @return Collection<string, Ref> */
    public static function all(string $system, string $entity): Collection
    {
        try {
            return self::fetch($entity);
        } catch (LinkUnavailable) {
            $own = $entity === 'location' ? Staff::user() : null;

            return $own instanceof StaffMember && $own->location_ref !== null && $own->location_name !== null
                ? collect([strtolower($own->location_ref) => new Ref($own->location_ref, $own->location_code, $own->location_name, true, [])]) : collect();
        }
    }

    /** id => label, for select boxes. */
    public static function options(string $system, string $entity, bool $activeOnly = true): array
    {
        return self::all($system, $entity)->when($activeOnly, fn ($all) => $all->where('active', true))
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->map(fn (Ref $r) => self::label($entity, $r))->all();
    }

    public static function get(string $system, string $entity, string|int|null $id): ?Ref
    {
        if ($id === null || $id === '') {
            return null;
        }
        $id = strtolower((string) $id);
        if (in_array($entity, self::BY_ID, true)) {
            self::load($entity, [$id]);

            return self::$byId[$entity][$id] ?? null;
        }

        return self::all($system, $entity)->get($id);
    }

    /** Asks for several records (BY_ID) in one question, before a list shows them. */
    public static function load(string $entity, iterable $ids): void
    {
        self::forgetWhenSettingsChange();
        $new = collect($ids)->filter()->map(fn ($id) => strtolower($id))->unique()->reject(fn ($id) => array_key_exists($id, self::$byId[$entity] ?? []))->values();
        if ($new->isEmpty()) {
            return;
        }
        foreach ($new->chunk(500) as $some) {
            try {
                $found = collect(self::ask($entity, ['ids' => $some->values()->all()]))->map(Ref::from(...))->keyBy(fn (Ref $r) => strtolower($r->id));
            } catch (LinkUnavailable) {
                return;
            }
            foreach ($some as $id) {
                self::$byId[$entity][$id] = $found->get($id);
            }
        }
    }

    /**
     * The name to show. While this system answers another one, a mark is given instead and the asking system fills in the
     * name (fill): asking a third system from here, or the asking one back, could leave both waiting for each other.
     */
    public static function name(string $system, string $entity, string|int|null $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        if (self::$answering > 0) {
            return "{{ref:$entity:".strtolower((string) $id).'}}';
        }
        $ref = self::get($system, $entity, $id);

        return match (true) {
            $ref !== null => self::label($entity, $ref),
            self::isOff($entity) => Systems::label(self::owner($entity)).' is offline',
            default => 'Unknown '.$entity,
        };
    }

    /** True when the owner was asked for this page and did not answer. */
    public static function isOff(string $entity): bool
    {
        return isset(self::$off[self::owner($entity)]);
    }

    /** "Inventory can't be reached…" when the owner is off, otherwise $otherwise: why a record could not be used. */
    public static function why(string $entity, string $otherwise): string
    {
        return self::isOff($entity) ? Systems::label(self::owner($entity))." can't be reached, so this can't be checked. Try again when it is on." : $otherwise;
    }

    /** Runs $work, the answer to another system, with marks in place of names. */
    public static function answering(callable $work): array
    {
        self::$answering++;
        try {
            return $work();
        } finally {
            self::$answering--;
        }
    }

    /** Puts the names in an answer from another system. */
    public static function fill(array $answer): array
    {
        if (self::$answering > 0) {
            return $answer; // the first asker does it
        }
        $asked = [];
        array_walk_recursive($answer, function ($value) use (&$asked) {
            if (is_string($value) && preg_match('/\{\{ref:(receipt|delivery):([0-9a-f-]+)\}\}/', $value, $m)) {
                $asked[$m[1]][] = $m[2];
            }
        });
        array_walk($asked, fn (array $ids, string $entity) => self::load($entity, $ids));
        array_walk_recursive($answer, function (&$value) {
            if (is_string($value) && str_contains($value, '{{ref:')) {
                $value = preg_replace_callback('/\{\{ref:([a-z_]+):([0-9a-f-]+)\}\}/', fn ($m) => isset(self::SOURCE[$m[1]]) ? self::name('', $m[1], $m[2]) : $m[0], $value);
            }
        });

        return $answer;
    }

    public static function forget(): void
    {
        self::$lists = self::$byId = self::$off = [];
    }

    private static function ask(string $entity, array $data = []): array
    {
        [$owner, $feed] = self::SOURCE[$entity];
        if (isset(self::$off[$owner])) {
            throw self::$off[$owner];
        }
        try {
            return Link::call($owner, "feed.$feed", $data)['records'] ?? [];
        } catch (LinkUnavailable $e) {
            throw self::$off[$owner] = $e;
        }
    }

    /** Which systems look offline can change while a test runs. */
    private static function forgetWhenSettingsChange(): void
    {
        static $seen = null;
        $now = implode(',', config('autobattery.pretend_offline')).'|'.implode(',', config('autobattery.systems'));
        if ($seen !== $now) {
            $seen = $now;
            self::forget();
        }
    }

    private static function label(string $entity, Ref $r): string
    {
        return $entity === 'product' ? $r->code.' · '.$r->name : $r->name;
    }
}
