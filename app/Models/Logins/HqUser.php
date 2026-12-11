<?php

namespace App\Models\Logins;

use App\Models\User;
use App\Systems\Hq\Models\Location;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** A login in the Hq database. */
class HqUser extends User
{
    protected $connection = 'hq';

    protected $table = 'users';

    protected $fillable = ['name', 'email', 'password', 'is_admin', 'staff_uuid', 'role', 'active', 'location_id'];

    protected static function booted(): void
    {
        static::creating(fn (self $user) => $user->staff_uuid ??= (string) Str::uuid());
    }

    /** R1: the location this staff member works at. */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
