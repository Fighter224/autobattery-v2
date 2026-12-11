<?php

namespace App\Models\Logins;

use App\Models\User;

/** A login in the Inventory database. */
class InventoryUser extends User
{
    protected $connection = 'inventory';

    protected $table = 'users';

    protected $fillable = ['name', 'email', 'password', 'is_admin', 'staff_uuid', 'role', 'active', 'location_ref'];
}
