<?php

namespace App\Systems\Procurement\Actions;

use App\Link\Outbox;
use App\Link\Refs;
use App\Support\Numbers;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\Receipt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PurchaseOrders
{
    public static function markOrdered(PurchaseOrder $po): void
    {
        self::expect($po, ['draft']);
        if ($po->lines()->count() === 0) {
            throw ValidationException::withMessages(['lines' => 'Add at least one product before ordering.']);
        }
        $po->update(['status' => 'ordered', 'ordered_at' => now()]);
    }

    /**
     * Records a delivery. $quantities: purchase_order_line id => quantity received now.
     * Inventory adds the stock (R6, then stock movements) and Accounting can bill the receipt (R25).
     */
    public static function receive(PurchaseOrder $po, array $quantities, string $supplierDocument, ?int $userId): Receipt
    {
        self::expect($po, ['ordered', 'partially_received']);

        return DB::connection('procurement')->transaction(function () use ($po, $quantities, $supplierDocument, $userId) {
            $po->load(['lines', 'supplier']);
            $lines = [];
            $total = 0.0;
            foreach ($po->lines as $line) {
                $qty = (int) ($quantities[$line->id] ?? 0);
                if ($qty < 0 || $qty > $line->outstanding()) {
                    throw ValidationException::withMessages(['quantities' => "Received quantity for a line must be between 0 and {$line->outstanding()}."]);
                }
                if ($qty === 0) {
                    continue;
                }
                $line->increment('received_qty', $qty);
                $lines[] = ['product_id' => $line->product_ref, 'quantity' => $qty, 'unit_cost' => (string) $line->unit_cost];
                $total += $qty * (float) $line->unit_cost;
            }
            if ($lines === []) {
                throw ValidationException::withMessages(['quantities' => 'Enter the quantity received for at least one product.']);
            }

            $receipt = Receipt::create([
                'receipt_number' => Numbers::next(Receipt::class, 'receipt_number', 'GRN'),
                'purchase_order_id' => $po->id, 'supplier_document' => $supplierDocument,
                'total_cost' => round($total, 2), 'status' => 'posted', 'received_at' => now(), 'received_by' => $userId,
            ]);
            $done = $po->lines->every(fn ($l) => $l->fresh()->outstanding() === 0);
            $po->update(['status' => $done ? 'received' : 'partially_received']);

            $location = Refs::get('procurement', 'location', $po->location_ref);
            Outbox::add('procurement', 'inventory', 'receipt.posted', $receipt->id, [
                'receipt_id' => $receipt->id, 'receipt_number' => $receipt->receipt_number, 'po_number' => $po->po_number,
                'supplier_name' => $po->supplier->name, 'location_id' => $po->location_ref, 'lines' => $lines,
            ]);
            Outbox::add('procurement', 'accounting', 'receipt.posted', $receipt->id, [
                'receipt_id' => $receipt->id, 'receipt_number' => $receipt->receipt_number, 'po_number' => $po->po_number,
                'supplier_id' => $po->supplier_id, 'supplier_name' => $po->supplier->name,
                'payment_terms_days' => $po->supplier->payment_terms_days, 'location_id' => $po->location_ref,
                'location_name' => $location?->name, 'total_cost' => (string) $receipt->total_cost,
                'supplier_document' => $supplierDocument, 'received_at' => $receipt->received_at->toDateString(),
            ]);

            return $receipt;
        });
    }

    public static function cancel(PurchaseOrder $po): void
    {
        self::expect($po, ['draft', 'ordered']);
        $po->update(['status' => 'cancelled', 'closed_at' => now()]);
    }

    /** Ends a partly received order: the rest will not come. */
    public static function close(PurchaseOrder $po, string $reason): void
    {
        self::expect($po, ['partially_received']);
        $po->update(['status' => 'closed', 'closed_at' => now(), 'closed_reason' => $reason]);
    }

    private static function expect(PurchaseOrder $po, array $statuses): void
    {
        if (! in_array($po->status, $statuses, true)) {
            throw ValidationException::withMessages(['status' => 'This purchase order is '.strtolower(PurchaseOrder::STATUSES[$po->status]).'.']);
        }
    }
}
