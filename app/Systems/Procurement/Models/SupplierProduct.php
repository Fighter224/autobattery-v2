<?php

namespace App\Systems\Procurement\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One battery on a supplier's price list: what the supplier charges for it. */
class SupplierProduct extends SystemModel
{
    protected $connection = 'procurement';

    protected function casts(): array
    {
        return ['unit_cost' => 'decimal:2', 'active' => 'boolean', 'price_changed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Remember when the cost was set or last changed.
        static::saving(function (SupplierProduct $p) {
            if (! $p->exists || $p->isDirty('unit_cost')) {
                $p->price_changed_at = now();
            }
        });
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
