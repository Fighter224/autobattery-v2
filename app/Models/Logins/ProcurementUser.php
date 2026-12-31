<?php

namespace App\Models\Logins;

/** Someone signed in to Procurement. */
class ProcurementUser extends StaffMember
{
    protected $connection = 'procurement';
}
