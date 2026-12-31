<?php

namespace App\Systems\Inventory\Actions;

use App\Systems\Inventory\Models\Product;
use App\Systems\Inventory\Models\StockBalance;
use App\Systems\Inventory\Models\StockMovement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Every change to stock goes through here: it writes a stock movement and updates the balance
 * for that location and product in one transaction. A movement from another system carries
 * source_system + source_ref, so receiving the same event twice changes nothing.
 */
final class StockLedger
{
    /** @return array<string, int> product id => units on hand at the location */
    public static function onHand(string $locationId): array
    {
        return StockBalance::where('location_ref', $locationId)->pluck('on_hand', 'product_id')->map(fn ($q) => (int) $q)->all();
    }

    public static function move(string $locationId, string $productId, string $type, int $quantity, array $extra = []): ?StockMovement
    {
        // Every movement has a source reference: it identifies the event and keeps the unique index working on every database.
        $extra['source_ref'] ??= (string) Str::uuid();

        return DB::connection('inventory')->transaction(function () use ($locationId, $productId, $type, $quantity, $extra) {
            if (StockMovement::where([
                'location_ref' => $locationId, 'product_id' => $productId, 'movement_type' => $type, 'source_ref' => $extra['source_ref'],
            ])->exists()) {
                return null;
            }
            if (! Product::whereKey($productId)->exists()) {
                throw ValidationException::withMessages(['product' => 'Unknown product '.$productId.'.']);
            }

            $balance = StockBalance::where(['location_ref' => $locationId, 'product_id' => $productId])->lockForUpdate()->first()
                ?? StockBalance::create(['location_ref' => $locationId, 'product_id' => $productId, 'on_hand' => 0, 'avg_cost' => 0]);

            if ($quantity < 0 && ($extra['must_have_stock'] ?? false) && $balance->on_hand + $quantity < 0) {
                throw ValidationException::withMessages(['quantity' => "Only {$balance->on_hand} in stock."]);
            }
            unset($extra['must_have_stock']);

            // Moving average cost: incoming stock with a cost changes the average; outgoing stock leaves at the average.
            $cost = $extra['unit_cost'] ?? null;
            if ($quantity > 0 && $cost !== null) {
                $before = max($balance->on_hand, 0);
                $balance->avg_cost = $before + $quantity > 0
                    ? (($before * (float) $balance->avg_cost) + ($quantity * (float) $cost)) / ($before + $quantity)
                    : $cost;
            }
            $balance->on_hand += $quantity;
            $balance->version++;
            $balance->save();

            return StockMovement::create($extra + [
                'location_ref' => $locationId, 'product_id' => $productId, 'movement_type' => $type, 'quantity' => $quantity,
                'unit_cost' => $cost ?? $balance->avg_cost, 'occurred_at' => now(),
            ]);
        });
    }

    /** Event from Procurement: goods received at a location. */
    public static function receiveGoods(array $p): void
    {
        DB::connection('inventory')->transaction(function () use ($p) {
            foreach ($p['lines'] as $line) {
                self::move($p['location_id'], $line['product_id'], 'receipt', (int) $line['quantity'], [
                    'unit_cost' => $line['unit_cost'], 'source_system' => 'procurement', 'source_ref' => $p['receipt_id'],
                    'reference_label' => $p['receipt_number'].' · '.$p['po_number'].' · '.$p['supplier_name'],
                ]);
            }
        });
    }

    /** Event from Sales: an invoice was issued, the batteries left the branch. */
    public static function sell(array $p): void
    {
        DB::connection('inventory')->transaction(function () use ($p) {
            foreach ($p['items'] as $item) {
                self::move($p['location_id'], $item['product_id'], 'sale', -(int) $item['quantity'], [
                    'source_system' => 'sales', 'source_ref' => $p['invoice_id'], 'reference_label' => $p['invoice_number'],
                    'occurred_at' => isset($p['issued_at']) ? Carbon::parse($p['issued_at']) : now(),
                ]);
            }
        });
    }

    /** Event from Sales: an issued invoice was cancelled, the batteries are back at the cost they left with. */
    public static function returnSale(array $p): void
    {
        DB::connection('inventory')->transaction(function () use ($p) {
            foreach ($p['items'] as $item) {
                $cost = StockMovement::where(['location_ref' => $p['location_id'], 'product_id' => $item['product_id'], 'movement_type' => 'sale',
                    'source_ref' => $p['invoice_id']])->value('unit_cost');
                self::move($p['location_id'], $item['product_id'], 'return', (int) $item['quantity'], [
                    'unit_cost' => $cost,
                    'source_system' => 'sales', 'source_ref' => $p['invoice_id'], 'reference_label' => $p['invoice_number'].' cancelled',
                ]);
            }
        });
    }
}
