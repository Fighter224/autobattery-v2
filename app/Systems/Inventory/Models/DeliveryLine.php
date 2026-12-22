<?php

namespace App\Systems\Inventory\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryLine extends SystemModel
{
    protected $connection = 'inventory';

    protected function casts(): array
    {
        return ['good_qty' => 'integer', 'defective_qty' => 'integer', 'unit_cost' => 'decimal:2'];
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
