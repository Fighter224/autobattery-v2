<?php

namespace App\Systems\Procurement\Actions;

use App\Link\Outbox;
use App\Link\Refs;
use App\Support\Notices;
use App\Support\Numbers;
use App\Systems\Procurement\Models\PurchaseOrderLine;
use App\Systems\Procurement\Models\Supplier;
use App\Systems\Procurement\Models\SupplierProduct;
use Illuminate\Support\Facades\DB;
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
            throw ValidationException::withMessages(['product_ref' => Refs::why('product', 'This product is not in Inventory\'s product list.')]);
        }
        $price = SupplierProduct::firstOrNew(['supplier_id' => $supplier->id, 'product_ref' => $productRef]);
        self::telling([$productRef], fn () => $price->fill(['unit_cost' => round((float) $unitCost, 2), 'active' => $active])->save());

        return $price;
    }

    /**
     * What each battery costs Inventory now: the highest current cost among its suppliers.
     *
     * @return array<string, float> product id => cost, only batteries that have one
     */
    public static function current(array $productRefs): array
    {
        return SupplierProduct::current()->whereIn('product_ref', $productRefs)->get()->groupBy('product_ref')
            ->map(fn ($prices) => (float) $prices->max(fn (SupplierProduct $p) => (float) $p->unit_cost))->all();
    }

    /** Runs $change and tells Inventory which costs it changed, so its managers can check the selling prices. */
    public static function telling(array $productRefs, callable $change): mixed
    {
        return DB::connection('procurement')->transaction(function () use ($productRefs, $change) {
            $before = self::current($productRefs);
            $result = $change();
            $after = self::current($productRefs);
            $changed = array_filter($after, fn (float $cost, string $id) => ($before[$id] ?? null) !== $cost, ARRAY_FILTER_USE_BOTH);
            if ($changed !== [] && ! Notices::isQuiet()) {
                // Costs are often set one after another: they wait a minute and go as one message, with the cost before the first change.
                Outbox::addTo('procurement', 'inventory', 'costs.changed', 'costs', fn (array $waiting) => [
                    'before' => ($waiting['before'] ?? []) + array_diff_key(array_intersect_key($before, $changed), $waiting['after'] ?? []),
                    'after' => $changed + ($waiting['after'] ?? []),
                ]);
            }

            return $result;
        });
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
