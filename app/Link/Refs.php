<?php

namespace App\Link;

/**
 * Reads the copies of other systems' records (link_references) in one system's database.
 * Entities: location (from HQ), product (from Inventory), supplier and receipt (from Procurement).
 */
final class Refs
{
    private const SOURCE = ['location' => 'hq', 'product' => 'inventory', 'supplier' => 'procurement', 'receipt' => 'procurement', 'backup_schedule' => 'hq'];

    /** @var array<string, array<string, LinkReference>> */
    private static array $cache = [];

    public static function query(string $system, string $entity)
    {
        return LinkReference::on($system)->where('source', self::SOURCE[$entity])->where('entity_type', $entity);
    }

    /** id => label, for select boxes. */
    public static function options(string $system, string $entity, bool $activeOnly = true): array
    {
        return self::query($system, $entity)->when($activeOnly, fn ($q) => $q->where('active', true))
            ->orderBy('name')->get()
            ->mapWithKeys(fn (LinkReference $r) => [$r->id => self::label($entity, $r)])->all();
    }

    public static function get(string $system, string $entity, ?string $id): ?LinkReference
    {
        if ($id === null) {
            return null;
        }
        $key = "$system:$entity";
        if (! isset(self::$cache[$key])) {
            self::$cache[$key] = self::query($system, $entity)->get()->keyBy('id')->all();
        }

        return self::$cache[$key][$id] ?? null;
    }

    public static function name(string $system, string $entity, ?string $id): ?string
    {
        $ref = self::get($system, $entity, $id);

        return $ref ? self::label($entity, $ref) : ($id ? 'Unknown '.$entity : null);
    }

    public static function forget(): void
    {
        self::$cache = [];
    }

    private static function label(string $entity, LinkReference $r): string
    {
        return match ($entity) {
            'product' => $r->code.' · '.$r->name,
            default => $r->name,
        };
    }
}
