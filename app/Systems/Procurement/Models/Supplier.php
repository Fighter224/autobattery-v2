<?php

namespace App\Systems\Procurement\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Supplier extends SystemModel
{
    protected $connection = 'procurement';

    protected function casts(): array
    {
        return ['active' => 'boolean', 'payment_terms_days' => 'integer', 'lead_time_days' => 'integer'];
    }

    /** R2: a supplier receives purchase orders. */
    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    /** What arrived from this supplier with defective units. */
    public function defects(): Builder
    {
        return DeliveredLine::where('supplier_id', strtolower($this->id));
    }

    /** The supplier's price list: batteries it sells and their cost. */
    public function products(): HasMany
    {
        return $this->hasMany(SupplierProduct::class);
    }
}
