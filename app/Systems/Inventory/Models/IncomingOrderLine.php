<?php

namespace App\Systems\Inventory\Models;

use App\Support\HeldInMemory;
use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product on an incoming order: the line of Procurement's purchase order, with Inventory's own count. Not saved (see IncomingOrder). */
class IncomingOrderLine extends SystemModel
{
    use HeldInMemory;

    protected function casts(): array
    {
        return ['ordered_qty' => 'integer', 'received_qty' => 'integer', 'not_replaced_qty' => 'integer', 'unit_cost' => 'decimal:2'];
    }

    protected static function readFromOwner(): void
    {
        IncomingOrder::readFromOwner();
    }

    public function incomingOrder(): BelongsTo
    {
        return $this->belongsTo(IncomingOrder::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withDefault(['sku' => 'Unknown battery', 'name' => 'Not in the product list']);
    }

    /** Units still to come: not the defective ones the supplier will not replace. */
    public function outstanding(): int
    {
        return max(0, $this->ordered_qty - $this->received_qty - $this->not_replaced_qty);
    }
}
