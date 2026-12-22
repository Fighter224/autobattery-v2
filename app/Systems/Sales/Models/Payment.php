<?php

namespace App\Systems\Sales\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends SystemModel
{
    protected $connection = 'sales';

    public const METHODS = ['cash' => 'Cash', 'card' => 'Card', 'transfer' => 'Bank transfer', 'ewallet' => 'E-wallet'];

    /** Methods where staff must add a picture (screenshot or receipt) when taking the payment on screen. */
    public const NEEDS_PICTURE = ['transfer', 'ewallet'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'tendered' => 'decimal:2', 'paid_at' => 'datetime'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
