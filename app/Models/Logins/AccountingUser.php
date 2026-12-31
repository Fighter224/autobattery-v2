<?php

namespace App\Models\Logins;

/** Someone signed in to Accounting. */
class AccountingUser extends StaffMember
{
    protected $connection = 'accounting';
}
