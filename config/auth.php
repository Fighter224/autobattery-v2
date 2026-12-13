<?php

use App\Models\Logins;

// Each system signs in against its own users table, so each has its own guard, provider and password broker.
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
