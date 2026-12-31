<?php

namespace App\Systems\Inventory\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What was counted for one product of a delivery. purchase_order_line_ref is the line of Procurement's order. */
class DeliveryLine extends SystemModel
{
    protected $connection = 'inventory';

    protected function casts(): array
    {
        return ['good_qty' => 'integer', 'defective_qty' => 'integer', 'unit_cost' => 'decimal:2', 'will_replace' => 'boolean'];
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
