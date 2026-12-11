<?php

namespace App\Systems\Procurement\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Receipt extends SystemModel
{
    protected $connection = 'procurement';

    protected function casts(): array
    {
        return ['received_at' => 'datetime', 'total_cost' => 'decimal:2'];
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }
}
