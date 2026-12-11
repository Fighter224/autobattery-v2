<?php

namespace App\Models\Logins;

use App\Models\User;

/** A login in the Accounting database. */
class AccountingUser extends User
{
    protected $connection = 'accounting';

    protected $table = 'users';

    protected $fillable = ['name', 'email', 'password', 'is_admin', 'staff_uuid', 'role', 'active', 'location_ref'];
}
