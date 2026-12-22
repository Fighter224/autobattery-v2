<?php

namespace App\Systems\Procurement\Models;

use App\Support\SystemModel;
use App\Systems\Procurement\Actions\SupplierPrices;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderLine extends SystemModel
{
    protected $connection = 'procurement';

    protected function casts(): array
    {
        return ['ordered_qty' => 'integer', 'received_qty' => 'integer', 'unit_cost' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        // The unit cost always comes from the supplier's price list, whatever the form sent.
        static::saving(fn (PurchaseOrderLine $line) => SupplierPrices::applyTo($line));
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function outstanding(): int
    {
        return max(0, $this->ordered_qty - $this->received_qty);
    }
}
