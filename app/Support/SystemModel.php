<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Base for business tables: UUID primary key, stored in the database of the system set in $connection. */
abstract class SystemModel extends Model
{
    use HasUuids;

    protected $guarded = ['id'];
}
