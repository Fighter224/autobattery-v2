<?php

namespace App\Systems\Accounting\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplierBill extends SystemModel
{
    protected $connection = 'accounting';

    /** Bills are paid in full. 'partial' is only for bills part paid before that rule; paying one takes the rest. */
    public const STATUSES = ['unpaid' => 'Unpaid', 'partial' => 'Part paid', 'paid' => 'Paid', 'void' => 'Void'];

    protected $attributes = ['kind' => 'goods'];

    /** Earlier versions also kept a "-DEF" record of defective units here. It is nothing to pay, so it is left out everywhere. */
    protected static function booted(): void
    {
        static::addGlobalScope('toPay', fn (Builder $query) => $query->where('kind', '!=', 'defects'));
    }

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
