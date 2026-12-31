<?php

namespace App\Systems\Procurement\Models;

use App\Link\Ref;
use App\Link\Refs;
use App\Support\HeldInMemory;
use App\Support\SystemModel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;

/**
 * What arrived for one purchase order line in a delivery: good units, and defective units with the reason. Inventory counted it
 * and owns it; here it is read from Inventory's API and joined with the order and the GRN. Nothing is saved. As a table
 * (the Defects page) it holds only the lines with defective units.
 */
class DeliveredLine extends SystemModel
{
    use HeldInMemory;

    /** What became of the defective units. Nobody sets this: it follows from the replacement choice and later deliveries. */
    public const REPLACEMENT = ['waiting' => 'Waiting for replacement', 'replaced' => 'Replaced', 'none' => 'No replacement'];

    protected function casts(): array
    {
        return ['good_qty' => 'integer', 'defective_qty' => 'integer', 'owed' => 'integer', 'will_replace' => 'boolean', 'received_at' => 'datetime'];
    }

    protected static function readFromOwner(): void
    {
        $defects = Refs::all('procurement', 'defect');
        self::hold('delivered_lines', $defects, function (Blueprint $t) {
            $t->string('id')->primary();
            foreach (['receipt_id', 'purchase_order_line_id', 'product_ref', 'sku', 'product_name', 'receipt_number', 'po_number', 'supplier_id', 'supplier_name', 'replacement'] as $text) {
                $t->string($text);
            }
            $t->string('defect_reason')->nullable();
            $t->dateTime('received_at')->index();
            $t->integer('good_qty');
            $t->integer('defective_qty');
            $t->integer('owed');
            $t->boolean('will_replace');
        }, fn () => self::joined($defects));
    }

    /** The defects with their GRN, order and status. One that has no GRN here yet is left out: its message is still on the way. */
    private static function joined(Collection $defects): array
    {
        $find = fn ($query, Collection $ids) => $ids->unique()->chunk(1000)->flatMap(fn ($some) => (clone $query)->whereIn('id', $some->values()->all())->get())->keyBy(fn ($r) => strtolower($r->id));
        $receipts = $find(Receipt::with('purchaseOrder.supplier'), $defects->map(fn (Ref $d) => $d->payload['delivery_id'])->values());
        $defects = $defects->filter(fn (Ref $d) => $receipts->has($d->payload['delivery_id']));
        $lines = $find(PurchaseOrderLine::query(), $defects->map(fn (Ref $d) => $d->payload['line_id'])->values());
        $rows = [];
        foreach ($defects->groupBy(fn (Ref $d) => $d->payload['line_id']) as $lineId => $ofLine) {
            // Later deliveries replace the oldest defects first, so what the order still misses belongs to the newest ones.
            $line = $lines->get($lineId);
            $missing = $line === null ? 0 : max(0, $line->ordered_qty - $line->received_qty - $ofLine->where('payload.will_replace', false)->sum('payload.defective_qty'));
            foreach ($ofLine->sortByDesc('payload.received_at') as $d) {
                $p = $d->payload;
                $receipt = $receipts->get($p['delivery_id']);
                $order = $receipt->purchaseOrder;
                $owed = $p['will_replace'] ? min($p['defective_qty'], $missing) : 0;
                $missing -= $owed;
                $rows[] = ['id' => $d->id, 'receipt_id' => $p['delivery_id'], 'purchase_order_line_id' => $lineId, 'product_ref' => $p['product_id'], 'sku' => $p['sku'],
                    'product_name' => $p['product_name'], 'receipt_number' => $receipt->receipt_number, 'po_number' => $order->po_number, 'supplier_id' => $order->supplier_id,
                    'supplier_name' => $order->supplier->name, 'defect_reason' => $p['defect_reason'], 'received_at' => $p['received_at'], 'good_qty' => $p['good_qty'],
                    'defective_qty' => $p['defective_qty'], 'owed' => $owed, 'will_replace' => $p['will_replace'],
                    'replacement' => match (true) {
                        ! $p['will_replace'] => 'none',
                        $owed === 0 => 'replaced',
                        in_array($order->status, ['closed', 'cancelled'], true) => 'none',
                        default => 'waiting',
                    }];
            }
        }

        return $rows;
    }

    /** Everything in one delivery, the good lines too. @return Collection<int, self> */
    public static function of(Receipt $receipt): Collection
    {
        $lines = collect(Refs::get('procurement', 'delivery', $receipt->id)?->payload['lines'] ?? []);
        $status = $lines->sum('defective_qty') > 0 ? self::where('receipt_id', $receipt->id)->pluck('replacement', 'id') : collect();

        return $lines->map(fn (array $l) => (new self)->forceFill(['id' => $l['id'], 'sku' => $l['sku'], 'product_name' => $l['product_name'], 'good_qty' => $l['good_qty'],
            'defective_qty' => $l['defective_qty'], 'defect_reason' => $l['defect_reason'], 'replacement' => $status[$l['id']] ?? null]));
    }
}
