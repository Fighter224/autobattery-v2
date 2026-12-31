<?php

namespace App\Models\Logins;

/** Someone signed in to Inventory. */
class InventoryUser extends StaffMember
{
    protected $connection = 'inventory';
}
