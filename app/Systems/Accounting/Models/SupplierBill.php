<?php

namespace App\Systems\Accounting\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplierBill extends SystemModel
{
    protected $connection = 'accounting';

    public const STATUSES = ['unpaid' => 'Unpaid', 'partial' => 'Part paid', 'paid' => 'Paid', 'void' => 'Void'];

    protected function casts(): array
    {
        return ['bill_date' => 'date', 'due_date' => 'date', 'amount' => 'decimal:2', 'paid_amount' => 'decimal:2'];
    }

    /** R26 */
    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class);
    }

    public function outstanding(): float
    {
        return round((float) $this->amount - (float) $this->paid_amount, 2);
    }
}
