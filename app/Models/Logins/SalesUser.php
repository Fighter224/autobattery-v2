<?php

namespace App\Models\Logins;

use App\Models\User;

/** A login in the Sales database. */
class SalesUser extends User
{
    protected $connection = 'sales';

    protected $table = 'users';

    protected $fillable = ['name', 'email', 'password', 'is_admin', 'staff_uuid', 'role', 'active', 'location_ref'];
}
