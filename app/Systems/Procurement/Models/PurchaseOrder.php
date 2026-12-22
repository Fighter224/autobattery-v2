<?php

namespace App\Systems\Procurement\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class PurchaseOrder extends SystemModel
{
    protected $connection = 'procurement';

    public const STATUSES = [
        'draft' => 'Draft', 'ordered' => 'Ordered', 'partially_received' => 'Partly received',
        'received' => 'Received', 'closed' => 'Closed', 'cancelled' => 'Cancelled',
    ];

    protected function casts(): array
    {
        return ['ordered_at' => 'datetime', 'expected_at' => 'date', 'closed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Lines are priced from the supplier's price list, so the supplier stays once products are added.
        static::updating(function (PurchaseOrder $po) {
            if ($po->isDirty('supplier_id') && $po->lines()->exists()) {
                throw ValidationException::withMessages(['supplier_id' => 'The supplier cannot change once products are added. Start a new purchase order.']);
            }
        });
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** R4 */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class);
    }

    /** R6 */
    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class);
    }

    public function total(): float
    {
        return (float) $this->lines->sum(fn (PurchaseOrderLine $l) => $l->ordered_qty * $l->unit_cost);
    }
}
