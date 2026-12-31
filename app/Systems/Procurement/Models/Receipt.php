<?php

namespace App\Systems\Procurement\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/** Goods received note (GRN). Its id is Inventory's delivery id. */
class Receipt extends SystemModel
{
    protected $connection = 'procurement';

    protected function casts(): array
    {
        return ['received_at' => 'datetime', 'total_cost' => 'decimal:2', 'defective_cost' => 'decimal:2'];
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /** What was in the delivery, read from Inventory (same id). Empty when Inventory is off. @return Collection<int, DeliveredLine> */
    public function delivered(): Collection
    {
        return DeliveredLine::of($this);
    }
}
