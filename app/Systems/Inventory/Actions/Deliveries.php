<?php

namespace App\Systems\Inventory\Actions;

use App\Link\Outbox;
use App\Systems\Inventory\Models\Delivery;
use App\Systems\Inventory\Models\IncomingOrder;
use App\Systems\Inventory\Models\IncomingOrderLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deliveries from suppliers, received at a location.
 * Procurement tells Inventory what is ordered (po.ordered) and when an order ends (po.closed); the location counts
 * what arrived, good units go into stock, and the delivery goes back to Procurement (delivery.received) for the GRN.
 */
final class Deliveries
{
    public const DEFECT_REASONS = ['Dead cell', 'Cracked case', 'Leaking', 'Wrong model', 'Damaged terminal'];

    /** Event from Procurement: a purchase order was sent to the supplier. Safe to run twice. */
    public static function expect(array $p): void
    {
        DB::connection('inventory')->transaction(function () use ($p) {
            $order = IncomingOrder::find($p['po_id']);
            if ($order === null) {
                $order = new IncomingOrder(['status' => 'open']);
                $order->id = $p['po_id'];
            }
            $order->fill([
                'po_number' => $p['po_number'], 'supplier_name' => $p['supplier_name'], 'location_ref' => $p['location_id'],
                'ordered_at' => $p['ordered_at'] ?? null, 'expected_at' => $p['expected_at'] ?? null,
            ])->save();

            foreach ($p['lines'] as $l) {
                // Lines already here keep what was received: Inventory counts that itself.
                if (IncomingOrderLine::whereKey($l['line_id'])->exists()) {
                    continue;
                }
                $line = new IncomingOrderLine([
                    'incoming_order_id' => $order->id, 'product_id' => $l['product_id'], 'ordered_qty' => (int) $l['ordered_qty'],
                    'received_qty' => max(0, (int) $l['ordered_qty'] - (int) $l['outstanding_qty']), 'unit_cost' => $l['unit_cost'],
                ]);
                $line->id = $l['line_id'];
                $line->save();
            }
        });
    }

    /** Event from Procurement: the order was cancelled or closed, nothing more will come. */
    public static function close(array $p): void
    {
        IncomingOrder::whereKey($p['po_id'])->where('status', 'open')->update(['status' => 'closed', 'closed_at' => now()]);
    }

    /**
     * Receives a delivery at the order's location.
     * $lines: incoming_order_line id => ['good' => int, 'defective' => int, 'reason' => ?string].
     * Good units go into stock at the order's unit cost; defective units never enter stock and stay owed by the supplier.
     */
    public static function receive(IncomingOrder $order, string $supplierDocument, array $lines, string $receivedBy): Delivery
    {
        if ($order->status !== 'open') {
            throw ValidationException::withMessages(['status' => 'This order is '.strtolower(IncomingOrder::STATUSES[$order->status]).'.']);
        }
        $supplierDocument = trim($supplierDocument);
        if ($supplierDocument === '') {
            throw ValidationException::withMessages(['supplier_document' => 'Enter the supplier delivery document number.']);
        }

        return DB::connection('inventory')->transaction(function () use ($order, $supplierDocument, $lines, $receivedBy) {
            $order = IncomingOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $order->load('lines.product');
            $delivery = Delivery::create([
                'incoming_order_id' => $order->id, 'location_ref' => $order->location_ref, 'supplier_document' => $supplierDocument,
                'received_at' => now(), 'received_by' => $receivedBy,
            ]);

            $units = 0;
            $sent = [];
            foreach ($order->lines as $line) {
                $good = (int) ($lines[$line->id]['good'] ?? 0);
                $defective = (int) ($lines[$line->id]['defective'] ?? 0);
                $reason = trim((string) ($lines[$line->id]['reason'] ?? ''));
                $name = $line->product->sku;
                if ($good < 0 || $defective < 0) {
                    throw ValidationException::withMessages(['lines' => "$name: quantities cannot be negative."]);
                }
                if ($good + $defective > $line->outstanding()) {
                    throw ValidationException::withMessages(['lines' => "$name: good and defective together can be at most {$line->outstanding()}."]);
                }
                if ($defective > 0 && $reason === '') {
                    throw ValidationException::withMessages(['lines' => "$name: give the reason for the defective units."]);
                }
                if ($good + $defective === 0) {
                    continue;
                }
                $units += $good + $defective;
                $delivery->lines()->create([
                    'incoming_order_line_id' => $line->id, 'product_id' => $line->product_id, 'good_qty' => $good, 'defective_qty' => $defective,
                    'defect_reason' => $defective > 0 ? mb_substr($reason, 0, 255) : null, 'unit_cost' => $line->unit_cost,
                ]);
                if ($good > 0) {
                    $line->increment('received_qty', $good);
                    StockLedger::move($order->location_ref, $line->product_id, 'receipt', $good, [
                        'unit_cost' => (string) $line->unit_cost, 'source_system' => 'procurement', 'source_ref' => $delivery->id,
                        'reference_label' => mb_substr($supplierDocument.' · '.$order->po_number.' · '.$order->supplier_name, 0, 120), 'recorded_by' => $receivedBy,
                    ]);
                }
                $sent[] = ['line_id' => $line->id, 'product_id' => $line->product_id, 'good_qty' => $good, 'defective_qty' => $defective,
                    'defect_reason' => $defective > 0 ? mb_substr($reason, 0, 255) : null, 'unit_cost' => (string) $line->unit_cost];
            }
            if ($units === 0) {
                throw ValidationException::withMessages(['lines' => 'Enter at least one unit received.']);
            }
            if ($order->lines->every(fn (IncomingOrderLine $l) => $l->outstanding() === 0)) {
                $order->update(['status' => 'received']);
            }

            Outbox::add('inventory', 'procurement', 'delivery.received', $delivery->id, [
                'delivery_id' => $delivery->id, 'po_id' => $order->id, 'po_number' => $order->po_number,
                'supplier_document' => $supplierDocument, 'received_at' => $delivery->received_at->toDateTimeString(),
                'received_by' => $receivedBy, 'location_id' => $order->location_ref, 'lines' => $sent,
            ]);

            return $delivery;
        });
    }
}
