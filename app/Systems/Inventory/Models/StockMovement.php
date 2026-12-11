<?php

namespace App\Systems\Inventory\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends SystemModel
{
    protected $connection = 'inventory';

    public const TYPES = [
        'receipt' => 'Goods received', 'sale' => 'Sold', 'transfer_out' => 'Transfer out',
        'transfer_in' => 'Transfer in', 'adjustment' => 'Adjustment', 'return' => 'Sale cancelled',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'unit_cost' => 'decimal:4', 'occurred_at' => 'datetime'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** R11 */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }
}
