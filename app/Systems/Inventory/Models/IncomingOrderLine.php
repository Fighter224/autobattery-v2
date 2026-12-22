<?php

namespace App\Systems\Inventory\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product on an incoming order. The id is the Procurement purchase order line id. */
class IncomingOrderLine extends SystemModel
{
    protected $connection = 'inventory';

    protected function casts(): array
    {
        return ['ordered_qty' => 'integer', 'received_qty' => 'integer', 'unit_cost' => 'decimal:2'];
    }

    public function incomingOrder(): BelongsTo
    {
        return $this->belongsTo(IncomingOrder::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function outstanding(): int
    {
        return max(0, $this->ordered_qty - $this->received_qty);
    }
}
