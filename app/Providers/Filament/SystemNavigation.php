<?php

namespace App\Providers\Filament;

/** The menu sections of each system, in order. Resources pick one with $navigationGroup. */
final class SystemNavigation
{
    public static function groups(string $system): array
    {
        return [...match ($system) {
            'hq' => ['Directory'],
            'procurement' => ['Buying', 'Suppliers'],
            'inventory' => ['Stock', 'Catalogue'],
            'sales' => ['Selling', 'Customers'],
            'accounting' => ['Suppliers', 'Running costs', 'Reports'],
        }, 'Settings'];
    }
}
