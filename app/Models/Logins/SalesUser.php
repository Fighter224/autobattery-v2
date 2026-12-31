<?php

namespace App\Models\Logins;

/** Someone signed in to Sales. */
class SalesUser extends StaffMember
{
    protected $connection = 'sales';
}
