<?php

namespace App\Systems\Sales\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends SystemModel
{
    protected $connection = 'sales';

    public const METHODS = ['cash' => 'Cash', 'card' => 'Card', 'transfer' => 'Bank transfer', 'ewallet' => 'E-wallet'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'tendered' => 'decimal:2', 'paid_at' => 'datetime'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
