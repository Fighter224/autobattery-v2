<?php

namespace App\Systems\Hq\Models;

use App\Models\Logins\HqUser;
use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Location extends SystemModel
{
    protected $connection = 'hq';

    public const TYPES = ['headquarters' => 'Headquarters', 'warehouse' => 'Warehouse', 'branch' => 'Branch'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /** R1: a location employs staff. */
    public function staff(): HasMany
    {
        return $this->hasMany(HqUser::class, 'location_id');
    }
}
