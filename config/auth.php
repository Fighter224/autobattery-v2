<?php

use App\Models\Logins;

// Only HQ has a users table; the others sign in through HQ's API (App\Link\StaffLogins). Each system still has its own guard and session.
$systems = [
    'hq' => Logins\HqUser::class,
    'procurement' => Logins\ProcurementUser::class,
    'inventory' => Logins\InventoryUser::class,
    'sales' => Logins\SalesUser::class,
    'accounting' => Logins\AccountingUser::class,
];

$guards = $providers = $passwords = [];
foreach ($systems as $system => $model) {
    $guards[$system] = ['driver' => 'session', 'provider' => $system];
    $providers[$system] = ['driver' => 'staff', 'model' => $model, 'system' => $system];
    $passwords[$system] = ['provider' => $system, 'table' => 'password_reset_tokens', 'expire' => 60, 'throttle' => 60];
}

return [
    'defaults' => ['guard' => 'hq', 'passwords' => 'hq'],
    'guards' => $guards,
    'providers' => $providers,
    'passwords' => $passwords,
    'password_timeout' => 10800,
];
