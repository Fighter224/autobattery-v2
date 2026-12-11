<?php

namespace App\Models\Logins;

use App\Models\User;

/** A login in the Procurement database. */
class ProcurementUser extends User
{
    protected $connection = 'procurement';

    protected $table = 'users';

    protected $fillable = ['name', 'email', 'password', 'is_admin', 'staff_uuid', 'role', 'active', 'location_ref'];
}
