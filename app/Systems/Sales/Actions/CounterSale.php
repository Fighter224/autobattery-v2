<?php

namespace App\Systems\Sales\Actions;

use App\Link\Link;
use App\Link\LinkUnavailable;
use App\Link\Refs;
use App\Support\Numbers;
use App\Systems\Sales\Models\Customer;
use App\Systems\Sales\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A sale at the counter in one go: the invoice is made, issued (Inventory takes the batteries out of the branch's stock),
 * paid in full and completed. A customer who pays later pays nothing now: the invoice stays issued until it is paid in full.
 */
final class CounterSale
{
    /**
     * @param  array{customer_id?: ?string, walk_in?: bool, vehicle_id?: ?string, location_ref: string, notes?: ?string,
     *     items: list<array{product_ref: string, quantity: int|string, unit_price: float|string, discount?: float|string|null, warranty_id?: ?string}>,
     *     pay_later?: bool, method?: ?string, tendered?: float|string|null, reference_no?: ?string, proof_path?: ?string}  $sale
     */
    public static function complete(array $sale, ?int $userId): Invoice
    {
        $items = array_values(array_filter($sale['items'] ?? [], fn ($i) => filled($i['product_ref'] ?? null)));
        if ($items === []) {
            throw ValidationException::withMessages(['items' => 'Add at least one battery.']);
        }
        self::checkStock($sale['location_ref'], $items);

        return DB::connection('sales')->transaction(function () use ($sale, $items, $userId) {
            $walkIn = ($sale['walk_in'] ?? false) || blank($sale['customer_id'] ?? null);
            $customerId = $walkIn ? Customer::firstOrCreate(['name' => 'Walk-in customer'], ['notes' => 'For counter sales without customer details.'])->id : $sale['customer_id'];

            $invoice = Numbers::create(Invoice::class, 'invoice_number', Invoice::numberPrefix($sale['location_ref']), [
                'customer_id' => $customerId,
                'vehicle_id' => $walkIn ? null : ($sale['vehicle_id'] ?? null), 'location_ref' => $sale['location_ref'],
                'status' => 'draft', 'notes' => $sale['notes'] ?? null, 'created_by' => $userId,
            ]);
            foreach ($items as $item) {
                $product = Refs::get('sales', 'product', $item['product_ref']);
                $invoice->items()->create([
                    'product_ref' => $item['product_ref'], 'sku' => $product?->code ?? '?', 'description' => $product?->name ?? 'Battery',
                    'warranty_id' => $item['warranty_id'] ?? null, 'quantity' => (int) $item['quantity'],
                    'unit_price' => (float) $item['unit_price'], 'discount' => (float) ($item['discount'] ?? 0), 'net_amount' => 0,
                ]);
            }
            Invoices::issue($invoice, stockChecked: true);
            $invoice->refresh();

            if (! ($sale['pay_later'] ?? false) && $invoice->balance() > 0) {
                $method = $sale['method'] ?? 'cash';
                Invoices::pay($invoice, $invoice->balance(), $method, $sale['reference_no'] ?? null,
                    $method === 'cash' && filled($sale['tendered'] ?? null) ? (float) $sale['tendered'] : null, $userId, $sale['proof_path'] ?? null);
                $invoice->refresh();
            }
            if ($invoice->balance() <= 0) {
                Invoices::complete($invoice);
            }

            return $invoice->fresh();
        });
    }

    /**
     * Units on hand at the branch, asked from Inventory. Null when Inventory cannot be reached: the sale may still go
     * ahead (the stock change waits in the outbox), so a shop is never stopped by a network problem.
     *
     * @return array<string, int>|null
     */
    public static function stockAt(?string $locationId): ?array
    {
        if (blank($locationId)) {
            return null;
        }
        try {
            return Link::call('inventory', 'stock', ['location_id' => $locationId])['on_hand'] ?? [];
        } catch (LinkUnavailable) {
            return null;
        }
    }

    /** Refuses a sale of more than the branch has. $items: product_ref and quantity of each line. */
    public static function checkStock(string $locationId, iterable $items): void
    {
        $stock = self::stockAt($locationId);
        if ($stock === null) {
            return;
        }
        $wanted = [];
        foreach ($items as $item) {
            $wanted[$item['product_ref']] = ($wanted[$item['product_ref']] ?? 0) + (int) $item['quantity'];
        }
        foreach ($wanted as $productId => $qty) {
            $has = $stock[$productId] ?? 0;
            if ($qty > $has) {
                $name = Refs::get('sales', 'product', $productId)?->name ?? 'a battery';
                throw ValidationException::withMessages(['items' => $has > 0 ? "Only $has of $name in stock at this branch." : "$name is out of stock at this branch."]);
            }
        }
    }
}
