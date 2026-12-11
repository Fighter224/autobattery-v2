<?php

namespace App\Systems\Sales\Models;

use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Vehicle extends SystemModel
{
    protected $connection = 'sales';

    protected function casts(): array
    {
        return ['active' => 'boolean', 'year' => 'integer'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** R18 */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function label(): string
    {
        return $this->plate_number.' · '.$this->car_brand.' '.$this->car_model;
    }
}
