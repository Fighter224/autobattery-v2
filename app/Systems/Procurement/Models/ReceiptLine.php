<?php

namespace App\Systems\Procurement\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What arrived for one purchase order line in a delivery: good units, and defective units with the reason. */
class ReceiptLine extends SystemModel
{
    protected $connection = 'procurement';

    protected function casts(): array
    {
        return ['good_qty' => 'integer', 'defective_qty' => 'integer', 'unit_cost' => 'decimal:2'];
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }

    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
    }
}
