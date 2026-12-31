<?php

namespace App\Systems\Sales\Models;

use App\Link\Refs;
use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class Invoice extends SystemModel
{
    protected $connection = 'sales';

    /** Invoice numbers carry the branch, for example INV-B01-261210-001, so every branch counts its own. */
    public static function numberPrefix(?string $locationId): string
    {
        $code = Refs::get('sales', 'location', $locationId)?->code;
        if ($code === null && $locationId !== null && Refs::isOff('location')) {
            throw ValidationException::withMessages(['location_ref' => Refs::why('location', '')]); // the number needs the branch code
        }

        return 'INV'.($code ? '-'.strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', $code)) : '');
    }

    public const STATUSES = ['draft' => 'Draft', 'issued' => 'Issued', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];

    protected function casts(): array
    {
        return ['subtotal' => 'decimal:2', 'discount_total' => 'decimal:2', 'net_total' => 'decimal:2', 'paid_total' => 'decimal:2',
            'issued_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** R20 */
    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    /** R23 */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function balance(): float
    {
        return round((float) $this->net_total - (float) $this->paid_total, 2);
    }
}
