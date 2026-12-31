<?php

return [
    // Which systems this computer runs, comma separated. All five on one laptop for a demo,
    // or one per computer (e.g. AUTOBATTERY_SYSTEMS=sales on the branch counter PC).
    'systems' => array_values(array_filter(array_map('trim', explode(',', (string) env('AUTOBATTERY_SYSTEMS', 'hq,procurement,inventory,sales,accounting'))))),

    // Address of each system's computer, used when that system is NOT run on this computer.
    'urls' => [
        'hq' => env('HQ_URL'),
        'procurement' => env('PROCUREMENT_URL'),
        'inventory' => env('INVENTORY_URL'),
        'sales' => env('SALES_URL'),
        'accounting' => env('ACCOUNTING_URL'),
    ],

    // Shared secret every system sends with its link requests. Must be the same on every computer.
    'link_token' => env('LINK_TOKEN'),

    // Encrypts the backup files. Empty: made from LINK_TOKEN. The same on every computer; keep a copy, backups cannot be opened without it.
    'backup_key' => env('BACKUP_KEY'),

    // Seconds to wait for another system before giving up (the data is kept and sent later).
    'link_timeout' => (int) env('LINK_TIMEOUT', 10),

    // Percent added to a battery's cost for the selling price Inventory suggests.
    'markup' => (float) env('MARKUP_PERCENT', 30),

    // For practice on one computer: systems that should look switched off, e.g. LINK_PRETEND_OFFLINE=hq,inventory
    'pretend_offline' => array_values(array_filter(array_map('trim', explode(',', (string) env('LINK_PRETEND_OFFLINE', ''))))),
];
