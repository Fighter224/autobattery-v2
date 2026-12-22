<?php

namespace App\Systems\Inventory\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A purchase order Procurement placed: goods expected at a location. The id is the Procurement purchase order id. */
class IncomingOrder extends SystemModel
{
    protected $connection = 'inventory';

    public const STATUSES = ['open' => 'To receive', 'received' => 'Received', 'closed' => 'Closed'];

    protected function casts(): array
    {
        return ['ordered_at' => 'datetime', 'expected_at' => 'date', 'closed_at' => 'datetime'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(IncomingOrderLine::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    /** Units still to come (good units only: defective ones are still owed). */
    public function outstanding(): int
    {
        return (int) $this->lines->sum(fn (IncomingOrderLine $l) => $l->outstanding());
    }
}
