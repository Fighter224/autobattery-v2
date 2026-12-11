<?php

namespace App\Systems\Sales\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends SystemModel
{
    protected $connection = 'sales';

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /** R16 */
    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }

    /** R17 */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
