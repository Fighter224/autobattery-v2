<?php

namespace App\Systems\Procurement\Actions;

use App\Link\Refs;
use App\Support\Numbers;
use App\Systems\Procurement\Models\PurchaseOrderLine;
use App\Systems\Procurement\Models\Supplier;
use App\Systems\Procurement\Models\SupplierProduct;
use Illuminate\Validation\ValidationException;

/** The supplier price list: which batteries a supplier sells and what each costs. Purchase orders take their unit cost from here. */
final class SupplierPrices
{
    /** Adds a battery to the supplier's price list or changes its cost. */
    public static function set(Supplier $supplier, string $productRef, float|string $unitCost, bool $active = true): SupplierProduct
    {
        if ((float) $unitCost < 0) {
            throw ValidationException::withMessages(['unit_cost' => 'The cost cannot be below zero.']);
        }
        if (! Refs::get('procurement', 'product', $productRef)) {
            throw ValidationException::withMessages(['product_ref' => 'This product is not in the product list from Inventory.']);
        }
        $price = SupplierProduct::firstOrNew(['supplier_id' => $supplier->id, 'product_ref' => $productRef]);
        $price->fill(['unit_cost' => round((float) $unitCost, 2), 'active' => $active])->save();

        return $price;
    }

    /** A note when the cost looks wrong: zero, or not below the product's selling price. Only a warning; it can still be saved. */
    public static function warning(?string $productRef, float|string|null $unitCost): ?string
    {
        if ($productRef === null || $unitCost === null || $unitCost === '') {
            return null;
        }
        $cost = (float) $unitCost;
        if ($cost <= 0) {
            return 'Check this: the cost is zero.';
        }
        $selling = Refs::get('procurement', 'product', $productRef)?->payload['selling_price'] ?? null;
        if ($selling !== null && (float) $selling > 0 && $cost >= (float) $selling) {
            return 'Check this: the cost is not below the selling price ('.Numbers::money((float) $selling).').';
        }

        return null;
    }

    /** product id => label, for the batteries the supplier sells now. */
    public static function productOptions(?string $supplierId): array
    {
        if (! $supplierId) {
            return [];
        }
        $refs = SupplierProduct::where(['supplier_id' => $supplierId, 'active' => true])->pluck('product_ref')->all();

        return array_intersect_key(Refs::options('procurement', 'product'), array_flip($refs));
    }

    /** The current cost of a battery from this supplier, or null when the supplier does not sell it. */
    public static function costFor(?string $supplierId, ?string $productRef): ?string
    {
        if (! $supplierId || ! $productRef) {
            return null;
        }
        $cost = SupplierProduct::where(['supplier_id' => $supplierId, 'product_ref' => $productRef, 'active' => true])->value('unit_cost');

        return $cost === null ? null : (string) $cost;
    }

    /**
     * Run before a purchase order line is saved: a new line, or one whose product or cost changed, takes the cost from the price list.
     * Lines saved before keep their cost, so old orders do not change when a price changes.
     */
    public static function applyTo(PurchaseOrderLine $line): void
    {
        if ($line->exists && ! $line->isDirty(['product_ref', 'unit_cost'])) {
            return;
        }
        $supplierId = $line->purchaseOrder?->supplier_id;
        $cost = self::costFor($supplierId, $line->product_ref);
        if ($cost === null) {
            throw ValidationException::withMessages(['lines' => 'This supplier does not sell '.Refs::name('procurement', 'product', $line->product_ref)
                .'. Add it to the supplier\'s price list first.']);
        }
        $line->unit_cost = $cost;
    }
}
