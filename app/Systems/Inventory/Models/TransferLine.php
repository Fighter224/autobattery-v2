<?php

namespace App\Systems\Inventory\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransferLine extends SystemModel
{
    protected $connection = 'inventory';

    protected function casts(): array
    {
        return ['requested_qty' => 'integer', 'dispatched_qty' => 'integer', 'received_qty' => 'integer'];
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
