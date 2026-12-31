<?php

namespace App\Systems\Inventory\Actions;

use App\Link\Refs;
use App\Support\Staff;
use App\Systems\Inventory\Models\Product;
use Illuminate\Validation\ValidationException;

/**
 * Selling prices. Inventory adds a battery without a price; Procurement sets what the supplier charges, which arrives here
 * as a shared list ("costs"); then a manager sets the selling price, seeing the cost. Sales cannot sell a battery without a price.
 */
final class Prices
{
    /** What the battery costs now: the highest current cost among its suppliers. Null when Procurement has not set one. */
    public static function cost(string $productId): ?float
    {
        $ref = Refs::get('inventory', 'cost', $productId);

        return $ref?->active ? (float) $ref->payload['unit_cost'] : null;
    }

    /** The cost plus the usual markup (MARKUP_PERCENT), rounded up to a whole ringgit. */
    public static function suggested(?float $cost): ?float
    {
        return $cost === null ? null : ceil(round($cost * (1 + config('autobattery.markup') / 100), 2));
    }

    /** For example "RM 60.00 (30% on the cost)". Null when the cost or the price is not known. */
    public static function profit(?float $cost, ?float $price): ?string
    {
        if (! $cost || ! $price) {
            return null;
        }

        return ($price < $cost ? '−' : '').'RM '.number_format(abs($price - $cost), 2).' ('.round(($price - $cost) / $cost * 100).'% on the cost)';
    }

    public static function set(Product $product, float|string $price): void
    {
        abort_unless(Staff::isManager(), 403, 'Only managers and admins can set selling prices.');
        if (round((float) $price, 2) <= 0) {
            throw ValidationException::withMessages(['selling_price' => 'The selling price must be more than zero.']);
        }
        $product->update(['selling_price' => round((float) $price, 2)]);
    }
}
