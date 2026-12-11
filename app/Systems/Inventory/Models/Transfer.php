<?php

namespace App\Systems\Inventory\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Transfer extends SystemModel
{
    protected $connection = 'inventory';

    public const STATUSES = [
        'requested' => 'Requested', 'approved' => 'Approved', 'dispatched' => 'On the way',
        'received' => 'Received', 'cancelled' => 'Cancelled',
    ];

    protected function casts(): array
    {
        return ['requested_at' => 'datetime', 'approved_at' => 'datetime', 'dispatched_at' => 'datetime',
            'received_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    /** R12 */
    public function lines(): HasMany
    {
        return $this->hasMany(TransferLine::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }
}
