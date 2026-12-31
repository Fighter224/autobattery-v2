<?php

namespace App\Systems\Procurement\Models;

use App\Link\Refs;
use App\Support\HeldInMemory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;

/**
 * A battery from Inventory's product list, with what each supplier charges for it. The list comes from Inventory's API for each
 * page and is only held in memory (connection "memory"), so it can be searched and sorted like a table. Nothing is saved.
 */
class Battery extends Model
{
    use HeldInMemory;

    protected $table = 'batteries';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }

    protected static function readFromOwner(): void
    {
        $batteries = Refs::all('procurement', 'product');
        self::hold('batteries', $batteries, function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('code');
            $t->string('name');
            $t->text('payload');
        }, fn () => $batteries->where('active', true)->map(fn ($b) => ['id' => $b->id, 'code' => (string) $b->code, 'name' => $b->name, 'payload' => json_encode($b->payload)]));
    }

    public function prices(): HasMany
    {
        return $this->hasMany(SupplierProduct::class, 'product_ref'); // in Procurement's own database
    }

    /** Has a cost Inventory can use: from a supplier it can be ordered from now. */
    public function scopeWithCost(Builder $query, bool $has = true): void
    {
        $query->{$has ? 'whereIn' : 'whereNotIn'}('id', SupplierProduct::current()->pluck('product_ref')->unique()->values()->all());
    }

    /** On this supplier's price list. */
    public function scopeSoldBy(Builder $query, string $supplierId): void
    {
        $query->whereIn('id', SupplierProduct::where('supplier_id', $supplierId)->pluck('product_ref')->all());
    }
}
