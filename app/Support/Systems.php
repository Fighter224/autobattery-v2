<?php

namespace App\Support;

use App\Models\User;

/** The five AutoBattery systems: names, colours, who may sign in, and which ones run on this computer. */
final class Systems
{
    public const ALL = ['hq', 'procurement', 'inventory', 'sales', 'accounting'];

    private const LABELS = [
        'hq' => 'HQ',
        'procurement' => 'Procurement',
        'inventory' => 'Inventory',
        'sales' => 'Sales',
        'accounting' => 'Accounting',
    ];

    /** Header colour of each system, the same as on the ERD. */
    private const COLOURS = [
        'hq' => '#E53935',
        'procurement' => '#FB8C00',
        'inventory' => '#F9A825',
        'sales' => '#43A047',
        'accounting' => '#1E88E5',
    ];

    /** Staff roles that may sign in to each system (admins may sign in everywhere). */
    private const ROLES = [
        'hq' => ['manager'],
        'procurement' => ['manager', 'storekeeper'],
        'inventory' => ['manager', 'storekeeper'],
        'sales' => ['manager', 'cashier'],
        'accounting' => ['manager', 'accountant'],
    ];

    public static function label(string $system): string
    {
        return self::LABELS[$system];
    }

    /** @return class-string<User> the signed-in person: HQ's users table for HQ, HQ's API for the others */
    public static function loginModel(string $system): string
    {
        return 'App\\Models\\Logins\\'.ucfirst($system).'User';
    }

    public static function colour(string $system): string
    {
        return self::COLOURS[$system];
    }

    public static function roles(string $system): array
    {
        return self::ROLES[$system];
    }

    /** The systems this computer runs. */
    public static function running(): array
    {
        return array_values(array_intersect(self::ALL, config('autobattery.systems')));
    }

    public static function runsHere(string $system): bool
    {
        return in_array($system, self::running(), true);
    }

    /** Where to open a system in the browser. */
    public static function url(string $system): ?string
    {
        if (self::runsHere($system)) {
            return url('/'.$system);
        }
        $base = config("autobattery.urls.$system");

        return $base ? rtrim($base, '/').'/'.$system : null;
    }
}
