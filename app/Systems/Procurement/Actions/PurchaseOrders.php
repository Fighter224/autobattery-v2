<?php

namespace App\Systems\Procurement\Actions;

use App\Link\Outbox;
use App\Link\Refs;
use App\Support\Numbers;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\PurchaseOrderLine;
use App\Systems\Procurement\Models\Receipt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Purchase orders. Goods are received in Inventory at the delivery location: Inventory sees each ordered purchase order
 * (po.ordered), counts good and defective units, and sends the delivery back (delivery.received). Procurement then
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
                    'outstanding_qty' => $l->outstanding(), 'unit_cost' => (string) $l->unit_cost,
                ])->values()->all(),
            ]);
        });
    }

    /**
     * Event from Inventory: a delivery was received at the order's location. Makes the GRN with its lines and tells Accounting.
     * Good units count as received; defective units are still owed, so the order stays partly received until replacements come
     * (or Procurement closes it). The receipt id is the Inventory delivery id, so the same event twice changes nothing.
     */
    public static function recordDelivery(array $p): ?Receipt
    {
        if (Receipt::whereKey($p['delivery_id'])->exists()) {
            return null;
        }

        return DB::connection('procurement')->transaction(function () use ($p) {
            $po = PurchaseOrder::with(['lines', 'supplier'])->lockForUpdate()->findOrFail($p['po_id']);
            $byId = $po->lines->keyBy('id');
            $good = $defective = 0.0;
            $rows = [];
            foreach ($p['lines'] as $l) {
                $line = $byId[$l['line_id']] ?? throw ValidationException::withMessages(['lines' => 'A delivered line is not on purchase order '.$po->po_number.'.']);
                $rows[] = [$line, (int) $l['good_qty'], (int) $l['defective_qty'], $l['defect_reason'] ?? null, (string) $l['unit_cost']];
                $good += (int) $l['good_qty'] * (float) $l['unit_cost'];
                $defective += (int) $l['defective_qty'] * (float) $l['unit_cost'];
            }

            $receipt = Receipt::unguarded(fn () => Numbers::create(Receipt::class, 'receipt_number', 'GRN', [
                'id' => $p['delivery_id'], 'purchase_order_id' => $po->id, 'supplier_document' => $p['supplier_document'],
                'total_cost' => round($good, 2), 'defective_cost' => round($defective, 2), 'status' => 'posted',
                'received_at' => Carbon::parse($p['received_at']), 'received_by' => null, 'received_by_name' => $p['received_by'] ?? null,
            ]));
            foreach ($rows as [$line, $goodQty, $defectiveQty, $reason, $cost]) {
                $receipt->lines()->create([
                    'purchase_order_line_id' => $line->id, 'product_ref' => $line->product_ref, 'good_qty' => $goodQty,
                    'defective_qty' => $defectiveQty, 'defect_reason' => $reason, 'unit_cost' => $cost,
                ]);
                if ($goodQty > 0) {
                    $line->increment('received_qty', $goodQty);
                }
            }
            // A closed or cancelled order keeps its status: the goods still arrived and are recorded.
            if (in_array($po->status, ['ordered', 'partially_received'], true)) {
                $done = $po->lines->every(fn (PurchaseOrderLine $l) => $l->outstanding() === 0);
                $po->update(['status' => $done ? 'received' : 'partially_received']);
            }

            $location = Refs::get('procurement', 'location', $po->location_ref);
            Outbox::add('procurement', 'accounting', 'receipt.posted', $receipt->id, [
                'receipt_id' => $receipt->id, 'receipt_number' => $receipt->receipt_number, 'po_number' => $po->po_number,
                'supplier_id' => $po->supplier_id, 'supplier_name' => $po->supplier->name,
                'payment_terms_days' => $po->supplier->payment_terms_days, 'location_id' => $po->location_ref,
                'location_name' => $location?->name, 'supplier_document' => $receipt->supplier_document,
                'received_at' => $receipt->received_at->toDateString(),
                // total_cost: the good units, the amount to pay. defect_total: the defective units, kept as a record only.
                'total_cost' => (string) $receipt->total_cost, 'good_total' => (string) $receipt->total_cost, 'defect_total' => (string) $receipt->defective_cost,
                'lines' => array_map(fn ($r) => [
                    'product_id' => $r[0]->product_ref, 'product_name' => Refs::name('procurement', 'product', $r[0]->product_ref),
                    'good_qty' => $r[1], 'defective_qty' => $r[2], 'defect_reason' => $r[3], 'unit_cost' => $r[4],
                ], $rows),
            ]);

            return $receipt;
        });
    }

    public static function cancel(PurchaseOrder $po): void
    {
        self::expect($po, ['draft', 'ordered']);
        DB::connection('procurement')->transaction(function () use ($po) {
            $wasOrdered = $po->status === 'ordered';
            $po->update(['status' => 'cancelled', 'closed_at' => now()]);
            if ($wasOrdered) {
                self::tellInventoryClosed($po);
            }
        });
    }

    /** Ends a partly received order: the rest will not come. */
    public static function close(PurchaseOrder $po, string $reason): void
    {
        self::expect($po, ['partially_received']);
        DB::connection('procurement')->transaction(function () use ($po, $reason) {
            $po->update(['status' => 'closed', 'closed_at' => now(), 'closed_reason' => $reason]);
            self::tellInventoryClosed($po);
        });
    }

    /** Inventory stops showing the order as a delivery to receive. */
    private static function tellInventoryClosed(PurchaseOrder $po): void
    {
        Outbox::add('procurement', 'inventory', 'po.closed', $po->id, ['po_id' => $po->id, 'po_number' => $po->po_number, 'status' => $po->status]);
    }

    private static function expect(PurchaseOrder $po, array $statuses): void
    {
        if (! in_array($po->status, $statuses, true)) {
            throw ValidationException::withMessages(['status' => 'This purchase order is '.strtolower(PurchaseOrder::STATUSES[$po->status]).'.']);
        }
    }
}
