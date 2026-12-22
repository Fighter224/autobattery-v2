<?php

namespace App\Link;

use App\Backup\Schedule;
use App\Models\Logins\HqUser;
use App\Systems\Hq\Models\Location;
use App\Systems\Inventory\Models\Product;
use App\Systems\Procurement\Models\Supplier;

/** The lists a system shares with the others. Each record: id, code, name, active, payload. */
final class Feeds
{
    public static function locations(): array
    {
        return Location::query()->orderBy('code')->get()->map(fn (Location $l) => [
            'id' => $l->id, 'code' => $l->code, 'name' => $l->name, 'active' => $l->active,
            'payload' => ['location_type' => $l->location_type, 'city' => $l->city],
        ])->all();
    }

    /** Staff logins, including the password hash, so staff use one password in every system. */
    public static function staff(): array
    {
        return HqUser::query()->whereNotNull('staff_uuid')->get()->map(self::staffRecord(...))->all();
    }

    public static function staffRecord(HqUser $u): array
    {
        return ['id' => $u->staff_uuid, 'code' => $u->email, 'name' => $u->name, 'active' => $u->active,
            'payload' => ['email' => $u->email, 'password' => $u->getAuthPassword(), 'role' => $u->role,
                'is_admin' => $u->is_admin, 'location_id' => $u->location_id]];
    }

    public static function products(): array
    {
        return Product::query()->orderBy('sku')->get()->map(fn (Product $p) => [
            'id' => $p->id, 'code' => $p->sku, 'name' => $p->name, 'active' => $p->active,
            'payload' => ['brand' => $p->brand, 'series' => $p->series, 'size' => $p->size,
                'selling_price' => (string) $p->selling_price, 'description' => $p->description],
        ])->all();
    }

    public static function suppliers(): array
    {
        return Supplier::query()->orderBy('name')->get()->map(fn (Supplier $s) => [
            'id' => $s->id, 'code' => null, 'name' => $s->name, 'active' => $s->active,
            'payload' => ['phone' => $s->phone, 'email' => $s->email, 'payment_terms_days' => $s->payment_terms_days],
        ])->all();
    }

    /** When each system backs itself up and how long HQ keeps the files (set at HQ). */
    public static function backupSchedules(): array
    {
        return Schedule::feed();
    }
}
