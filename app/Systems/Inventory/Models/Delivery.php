<?php

namespace App\Systems\Inventory\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One delivery received at a location. purchase_order_ref is Procurement's order; this id is sent to Procurement and becomes the receipt id. */
class Delivery extends SystemModel
{
    protected $connection = 'inventory';

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(DeliveryLine::class);
    }
}
