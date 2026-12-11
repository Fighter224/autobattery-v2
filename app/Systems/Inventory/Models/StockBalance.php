<?php

namespace App\Systems\Inventory\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockBalance extends SystemModel
{
    protected $connection = 'inventory';

    protected function casts(): array
    {
        return ['on_hand' => 'integer', 'avg_cost' => 'decimal:4', 'reorder_level' => 'integer', 'version' => 'integer'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
