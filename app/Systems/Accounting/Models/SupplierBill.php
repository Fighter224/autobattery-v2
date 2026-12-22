<?php

namespace App\Systems\Accounting\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplierBill extends SystemModel
{
    protected $connection = 'accounting';

    /** record: a defect bill, kept as a record of defective units sent back; never paid. */
    public const STATUSES = ['unpaid' => 'Unpaid', 'partial' => 'Part paid', 'paid' => 'Paid', 'void' => 'Void', 'record' => 'Record'];

    /** goods: the good units of a delivery (to pay), or a bill not from a delivery. defects: the defective units (record only). */
    public const KINDS = ['goods' => 'Goods', 'defects' => 'Defects'];

    protected $attributes = ['kind' => 'goods'];

    protected function casts(): array
    {
        return ['bill_date' => 'date', 'due_date' => 'date', 'amount' => 'decimal:2', 'paid_amount' => 'decimal:2'];
    }

    /** R26 */
    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class);
    }

    /** Made automatically from a delivery: supplier, amount and bill number come from it. */
    public function fromDelivery(): bool
    {
        return $this->receipt_ref !== null;
    }

    public function outstanding(): float
    {
        return round((float) $this->amount - (float) $this->paid_amount, 2);
    }
}
