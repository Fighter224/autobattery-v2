<?php

namespace App\Systems\Inventory\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends SystemModel
{
    protected $connection = 'inventory';

    protected function casts(): array
    {
        return ['active' => 'boolean', 'selling_price' => 'decimal:2'];
    }

    /** Zero means no price yet: Sales cannot sell it. */
    public function hasPrice(): bool
    {
        return (float) $this->selling_price > 0;
    }

    /** R7 */
    public function balances(): HasMany
    {
        return $this->hasMany(StockBalance::class);
    }

    /** R9 */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }
}
