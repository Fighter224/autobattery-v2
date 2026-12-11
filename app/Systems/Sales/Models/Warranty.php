<?php

namespace App\Systems\Sales\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Warranty extends SystemModel
{
    protected $connection = 'sales';

    protected function casts(): array
    {
        return ['active' => 'boolean', 'duration_months' => 'integer', 'max_mileage_km' => 'integer'];
    }

    /** R22 */
    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }
}
