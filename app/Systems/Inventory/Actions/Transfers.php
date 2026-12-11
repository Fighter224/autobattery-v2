<?php

namespace App\Systems\Inventory\Actions;

use App\Systems\Inventory\Models\Transfer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Moving stock between two locations: requested → approved → on the way → received. */
final class Transfers
{
    public static function approve(Transfer $t): void
    {
        self::expect($t, ['requested']);
        $t->update(['status' => 'approved', 'approved_at' => now()]);
    }

    /** $quantities: transfer_line id => quantity sent. Stock leaves the source location now (R11). */
    public static function dispatch(Transfer $t, array $quantities, string $by): void
    {
        self::expect($t, ['approved']);
        DB::connection('inventory')->transaction(function () use ($t, $quantities, $by) {
            $any = false;
            foreach ($t->lines as $line) {
                $qty = (int) ($quantities[$line->id] ?? $line->requested_qty);
                if ($qty < 0) {
                    throw ValidationException::withMessages(['quantities' => 'Quantities cannot be negative.']);
                }
                $line->update(['dispatched_qty' => $qty]);
                if ($qty > 0) {
                    $any = true;
                    StockLedger::move($t->source_location_ref, $line->product_id, 'transfer_out', -$qty, [
                        'transfer_id' => $t->id, 'source_ref' => $t->id, 'reference_label' => $t->transfer_number, 'recorded_by' => $by, 'must_have_stock' => true,
                    ]);
                }
            }
            if (! $any) {
                throw ValidationException::withMessages(['quantities' => 'Send at least one battery.']);
            }
            $t->update(['status' => 'dispatched', 'dispatched_at' => now(), 'dispatched_by' => $by]);
        });
    }

    /** $quantities: transfer_line id => quantity that arrived. Stock arrives at the destination at the cost it left with. */
    public static function receive(Transfer $t, array $quantities, string $by, ?string $shortageReason): void
    {
        self::expect($t, ['dispatched']);
        DB::connection('inventory')->transaction(function () use ($t, $quantities, $by, $shortageReason) {
            $short = false;
            foreach ($t->lines as $line) {
                $qty = (int) ($quantities[$line->id] ?? $line->dispatched_qty);
                if ($qty < 0 || $qty > $line->dispatched_qty) {
                    throw ValidationException::withMessages(['quantities' => 'Received quantity must be between 0 and the quantity sent.']);
                }
                $short = $short || $qty < $line->dispatched_qty;
                $line->update(['received_qty' => $qty]);
                if ($qty > 0) {
                    $cost = $t->movements()->where(['product_id' => $line->product_id, 'movement_type' => 'transfer_out'])->value('unit_cost');
                    StockLedger::move($t->destination_location_ref, $line->product_id, 'transfer_in', $qty, [
                        'transfer_id' => $t->id, 'source_ref' => $t->id, 'unit_cost' => $cost, 'reference_label' => $t->transfer_number, 'recorded_by' => $by,
                    ]);
                }
            }
            if ($short && blank($shortageReason)) {
                throw ValidationException::withMessages(['shortage_reason' => 'Say why less arrived than was sent.']);
            }
            $t->update(['status' => 'received', 'received_at' => now(), 'received_by' => $by, 'shortage_reason' => $short ? $shortageReason : null]);
        });
    }

    public static function cancel(Transfer $t): void
    {
        self::expect($t, ['requested', 'approved']);
        $t->update(['status' => 'cancelled', 'closed_at' => now()]);
    }

    private static function expect(Transfer $t, array $statuses): void
    {
        if (! in_array($t->status, $statuses, true)) {
            throw ValidationException::withMessages(['status' => 'This transfer is '.strtolower(Transfer::STATUSES[$t->status] ?? $t->status).'.']);
        }
    }
}
