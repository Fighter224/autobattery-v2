<?php

namespace App\Systems\Accounting\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierPayment extends SystemModel
{
    protected $connection = 'accounting';

    public const METHODS = ['transfer' => 'Bank transfer', 'cheque' => 'Cheque', 'cash' => 'Cash'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_at' => 'date'];
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(SupplierBill::class, 'supplier_bill_id');
    }
}
