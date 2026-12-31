<?php

namespace App\Systems\Inventory\Actions;

use App\Link\LinkUnavailable;
use App\Link\Outbox;
use App\Link\Refs;
use App\Systems\Inventory\Models\Delivery;
use App\Systems\Inventory\Models\IncomingOrder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deliveries from suppliers, received at a location.
 * What is ordered is read from Procurement; the location counts what arrived, good units go into stock, and
 * Procurement is told (delivery.received), which makes the GRN.
 */
final class Deliveries
{
    public const DEFECT_REASONS = ['Dead cell', 'Cracked case', 'Leaking', 'Wrong model', 'Damaged terminal'];

    /**
     * Receives a delivery at the order's location.
     * $lines: purchase order line id => ['good' => int, 'defective' => int, 'reason' => ?string, 'replace' => ?bool].
     * Good units go into stock at the order's unit cost; defective units never enter stock. They stay owed by the
     * supplier, unless 'replace' is false: then they are not waited for.
     */
    public static function receive(IncomingOrder $order, string $supplierDocument, array $lines, string $receivedBy): Delivery
    {
        $supplierDocument = trim($supplierDocument);
        if ($supplierDocument === '') {
            throw ValidationException::withMessages(['supplier_document' => 'Enter the supplier delivery document number.']);
        }

        // One delivery of an order at a time, so two people cannot receive the same units.
        $lock = Cache::lock('receive:'.$order->id, 60);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['status' => 'Someone is receiving this order right now. Look at it again in a moment.']);
        }
        try {
            $order = self::asItIsNow($order->id);

            return DB::connection('inventory')->transaction(fn () => self::store($order, $supplierDocument, $lines, $receivedBy));
        } finally {
            $lock->release();
        }
    }

    /** Asks Procurement again: the order can have been closed or cancelled since the page was opened. */
    private static function asItIsNow(string $id): IncomingOrder
    {
        Refs::forget();
        try {
            Refs::fetch('order');
        } catch (LinkUnavailable) {
            throw ValidationException::withMessages(['status' => "Procurement can't be reached, so what was ordered can't be checked. Nothing was received. Try again when Procurement is on."]);
        }
        $order = IncomingOrder::with('lines.product')->find($id) ?? throw ValidationException::withMessages(['status' => 'Procurement no longer has this order.']);
        if ($order->status !== 'open') {
            throw ValidationException::withMessages(['status' => 'This order is '.strtolower(IncomingOrder::STATUSES[$order->status]).'.']);
        }

        return $order;
    }

    private static function store(IncomingOrder $order, string $supplierDocument, array $lines, string $receivedBy): Delivery
    {
        $delivery = Delivery::create([
            'purchase_order_ref' => $order->id, 'location_ref' => $order->location_ref, 'supplier_document' => $supplierDocument,
            'received_at' => now(), 'received_by' => $receivedBy,
        ]);

        $units = $left = 0;
        $sent = [];
        foreach ($order->lines as $line) {
            $good = (int) ($lines[$line->id]['good'] ?? 0);
            $defective = (int) ($lines[$line->id]['defective'] ?? 0);
            $reason = trim((string) ($lines[$line->id]['reason'] ?? ''));
            $replace = $defective === 0 || ($lines[$line->id]['replace'] ?? true);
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
            $left += $line->outstanding() - $good - ($replace ? 0 : $defective);
            if ($good + $defective === 0) {
                continue;
            }
            $units += $good + $defective;
            $counted = ['product_id' => $line->product_id, 'good_qty' => $good, 'defective_qty' => $defective,
                'defect_reason' => $defective > 0 ? mb_substr($reason, 0, 255) : null, 'unit_cost' => (string) $line->unit_cost, 'will_replace' => $replace];
            $delivery->lines()->create(['purchase_order_line_ref' => $line->id] + $counted);
            if ($good > 0) {
                StockLedger::move($order->location_ref, $line->product_id, 'receipt', $good, [
                    'unit_cost' => (string) $line->unit_cost, 'source_system' => 'procurement', 'source_ref' => $delivery->id,
                    'reference_label' => mb_substr($supplierDocument.' · '.$order->po_number.' · '.$order->supplier_name, 0, 120), 'recorded_by' => $receivedBy,
                ]);
            }
            $sent[] = ['line_id' => $line->id] + $counted;
        }
        if ($units === 0) {
            throw ValidationException::withMessages(['lines' => 'Enter at least one unit received.']);
        }

        Outbox::add('inventory', 'procurement', 'delivery.received', $delivery->id, [
            'delivery_id' => $delivery->id, 'po_id' => $order->id, 'po_number' => $order->po_number,
            'supplier_document' => $supplierDocument, 'received_at' => $delivery->received_at->toDateTimeString(),
            'received_by' => $receivedBy, 'location_id' => $order->location_ref, 'lines' => $sent,
            // Nothing more to come. Procurement cannot ask: it is answering Inventory at that moment.
            'complete' => $left === 0,
        ]);

        return $delivery;
    }
}
