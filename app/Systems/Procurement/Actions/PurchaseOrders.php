<?php

namespace App\Systems\Procurement\Actions;

use App\Link\Outbox;
use App\Support\Locked;
use App\Support\Numbers;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\PurchaseOrderLine;
use App\Systems\Procurement\Models\Receipt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Purchase orders. Goods are received in Inventory at the delivery location: Inventory reads the ordered purchase orders
 * from here, counts good and defective units, and sends the delivery back (delivery.received). Procurement then
 * makes the goods received note (GRN) and Accounting gets it to bill (receipt.posted).
 */
final class PurchaseOrders
{
    public static function markOrdered(PurchaseOrder $po): void
    {
        self::expect($po, ['draft']);
        if ($po->lines()->count() === 0) {
            throw ValidationException::withMessages(['lines' => 'Add at least one product before ordering.']);
        }
        DB::connection('procurement')->transaction(function () use ($po) {
            $po->update(['status' => 'ordered', 'ordered_at' => now()]);
            $po->load(['lines', 'supplier']);
            Outbox::add('procurement', 'inventory', 'po.ordered', $po->id, [
                'po_id' => $po->id, 'po_number' => $po->po_number, 'supplier_name' => $po->supplier->name, 'location_id' => $po->location_ref,
                'ordered_at' => $po->ordered_at->toDateTimeString(), 'expected_at' => $po->expected_at?->toDateString(),
                'lines' => $po->lines->map(fn (PurchaseOrderLine $l) => [
                    'line_id' => $l->id, 'product_id' => $l->product_ref, 'ordered_qty' => $l->ordered_qty,
                    'unit_cost' => (string) $l->unit_cost,
                ])->values()->all(),
            ]);
        });
    }

    /**
     * Event from Inventory: a delivery was received at the order's location. Makes the GRN and tells Accounting; what was in
     * the delivery stays in Inventory.
     * Good units count as received; defective units are still owed, so the order stays partly received until replacements come
     * (or Procurement closes it), unless Inventory chose "No replacement". The receipt id is the Inventory delivery id, so the same event twice changes nothing.
     */
    public static function recordDelivery(array $p): ?Receipt
    {
        if (Receipt::whereKey($p['delivery_id'])->exists()) {
            return null;
        }

        return DB::connection('procurement')->transaction(function () use ($p) {
            $po = PurchaseOrder::with(['lines', 'supplier'])->lockForUpdate()->findOrFail($p['po_id']);
            // SQL Server gives ids in capitals, the link in small letters.
            $byId = $po->lines->keyBy(fn (PurchaseOrderLine $l) => strtolower($l->id));
            $good = $defective = 0.0;
            $rows = [];
            foreach ($p['lines'] as $l) {
                $line = $byId[strtolower($l['line_id'])] ?? throw ValidationException::withMessages(['lines' => 'A delivered line is not on purchase order '.$po->po_number.'.']);
                $rows[] = [$line, (int) $l['good_qty'], (int) $l['defective_qty'], $l['defect_reason'] ?? null, (string) $l['unit_cost'], (bool) ($l['will_replace'] ?? true)];
                $good += (int) $l['good_qty'] * (float) $l['unit_cost'];
                $defective += (int) $l['defective_qty'] * (float) $l['unit_cost'];
            }

            $receipt = Receipt::unguarded(fn () => Numbers::create(Receipt::class, 'receipt_number', 'GRN', [
                'id' => $p['delivery_id'], 'purchase_order_id' => $po->id, 'supplier_document' => $p['supplier_document'],
                'total_cost' => round($good, 2), 'defective_cost' => round($defective, 2), 'status' => 'posted',
                'received_at' => Carbon::parse($p['received_at']), 'received_by' => null, 'received_by_name' => $p['received_by'] ?? null,
            ]));
            foreach ($rows as [$line, $goodQty]) {
                if ($goodQty > 0) {
                    $line->increment('received_qty', $goodQty);
                }
            }
            Locked::fresh($po); // the trigger purchase_order_lines_update_order has set the status from the good units
            // Left to do here: a delivery without good units, and defective units that will not be replaced.
            // A closed or cancelled order keeps its status: the goods still arrived and are recorded.
            if (in_array($po->status, ['ordered', 'partially_received'], true)) {
                // Inventory says when nothing more is to come: it knows which defective units will not be replaced.
                $done = $p['complete'] ?? $po->lines->every(fn (PurchaseOrderLine $l) => $l->received_qty >= $l->ordered_qty);
                $po->update(['status' => $done ? 'received' : 'partially_received']);
            }

            Outbox::add('procurement', 'accounting', 'receipt.posted', $receipt->id, [
                'receipt_id' => $receipt->id, 'receipt_number' => $receipt->receipt_number, 'po_number' => $po->po_number,
                'supplier_id' => $po->supplier_id, 'supplier_name' => $po->supplier->name,
                'payment_terms_days' => $po->supplier->payment_terms_days, 'location_id' => $po->location_ref,
                'supplier_document' => $receipt->supplier_document,
                'received_at' => $receipt->received_at->toDateString(),
                // total_cost: the good units, the amount to pay. defect_total: the defective units, kept as a record only.
                'total_cost' => (string) $receipt->total_cost, 'good_total' => (string) $receipt->total_cost, 'defect_total' => (string) $receipt->defective_cost,
                'lines' => array_map(fn ($r) => [
                    'product_id' => $r[0]->product_ref,
                    'good_qty' => $r[1], 'defective_qty' => $r[2], 'defect_reason' => $r[3], 'unit_cost' => $r[4], 'will_replace' => $r[5],
                ], $rows),
            ]);

            return $receipt;
        });
    }

    public static function cancel(PurchaseOrder $po): void
    {
        self::expect($po, ['draft', 'ordered']);
        DB::connection('procurement')->transaction(function () use ($po) {
            $po->update(['status' => 'cancelled', 'closed_at' => now()]);
        });
    }

    /** Ends a partly received order: the rest will not come. */
    public static function close(PurchaseOrder $po, string $reason): void
    {
        self::expect($po, ['partially_received']);
        DB::connection('procurement')->transaction(function () use ($po, $reason) {
            $po->update(['status' => 'closed', 'closed_at' => now(), 'closed_reason' => $reason]);
        });
    }

    private static function expect(PurchaseOrder $po, array $statuses): void
    {
        if (! in_array($po->status, $statuses, true)) {
            throw ValidationException::withMessages(['status' => 'This purchase order is '.strtolower(PurchaseOrder::STATUSES[$po->status]).'.']);
        }
    }
}
