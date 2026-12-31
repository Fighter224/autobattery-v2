<?php

namespace App\Systems\Inventory\Models;

use App\Link\Ref;
use App\Link\Refs;
use App\Support\HeldInMemory;
use App\Support\SystemModel;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;

/**
 * A purchase order as the location that receives it sees it. The order is Procurement's: it is read from its API for each page
 * and not saved here. What was received is Inventory's own count (deliveries), so an order Procurement has not been told about
 * yet can never be received twice.
 */
class IncomingOrder extends SystemModel
{
    use HeldInMemory;

    public const STATUSES = ['open' => 'To receive', 'received' => 'Received', 'closed' => 'Closed'];

    protected function casts(): array
    {
        return ['ordered_at' => 'datetime', 'expected_at' => 'date', 'closed_at' => 'datetime'];
    }

    public static function readFromOwner(): void
    {
        $orders = Refs::all('inventory', 'order');
        $rows = null;
        $read = function () use ($orders, &$rows) {
            return $rows ??= self::withOwnCount($orders);
        };
        self::hold('incoming_order_lines', $orders, function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('incoming_order_id')->index();
            $t->string('product_id');
            $t->integer('ordered_qty');
            $t->integer('received_qty');
            $t->integer('not_replaced_qty');
            $t->decimal('unit_cost', 14, 2);
        }, fn () => $read()['lines']);
        self::hold('incoming_orders', $orders, function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('po_number');
            $t->string('supplier_name');
            $t->string('location_ref');
            $t->string('status');
            $t->dateTime('ordered_at')->nullable();
            $t->date('expected_at')->nullable();
            $t->dateTime('closed_at')->nullable();
        }, fn () => $read()['orders']);
    }

    /** @return array{orders: list<array>, lines: list<array>} Procurement's orders with what Inventory counted in for each line */
    private static function withOwnCount($orders): array
    {
        $counted = DeliveryLine::query()->toBase()->groupBy('purchase_order_line_ref')
            ->selectRaw('purchase_order_line_ref as line, sum(good_qty) as good, sum(case when will_replace = ? then defective_qty else 0 end) as not_replaced', [false])
            ->get()->keyBy(fn ($r) => strtolower($r->line));
        $out = ['orders' => [], 'lines' => []];
        foreach ($orders as $order) {
            /** @var Ref $order */
            $p = $order->payload;
            $left = 0;
            foreach ($p['lines'] as $l) {
                $own = $counted->get(strtolower($l['line_id']));
                // Procurement's number is the higher one only for goods from before Inventory did the receiving.
                $received = max((int) ($own->good ?? 0), (int) $l['received_qty']);
                $notReplaced = (int) ($own->not_replaced ?? 0);
                $left += max(0, $l['ordered_qty'] - $received - $notReplaced);
                $out['lines'][] = ['id' => $l['line_id'], 'incoming_order_id' => $order->id, 'product_id' => $l['product_id'], 'ordered_qty' => $l['ordered_qty'],
                    'received_qty' => $received, 'not_replaced_qty' => $notReplaced, 'unit_cost' => $l['unit_cost']];
            }
            $out['orders'][] = ['id' => $order->id, 'po_number' => $order->code, 'supplier_name' => $p['supplier_name'], 'location_ref' => $p['location_id'],
                'status' => match (true) {
                    $p['status'] === 'received' || $left === 0 => 'received',
                    in_array($p['status'], ['closed', 'cancelled'], true) => 'closed',
                    default => 'open',
                }, 'ordered_at' => $p['ordered_at'], 'expected_at' => $p['expected_at'], 'closed_at' => $p['closed_at']];
        }

        return $out;
    }

    public function lines(): HasMany
    {
        return $this->hasMany(IncomingOrderLine::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class, 'purchase_order_ref'); // in Inventory's own database
    }

    /**
     * The document number suggested for the next delivery: PO-261221-001 gives DO-261221-001, and a later delivery of the same
     * order DO-261221-001-2. The supplier bill in Accounting gets the same number.
     */
    public function nextDocument(): string
    {
        $before = $this->deliveries()->count();

        return 'DO-'.preg_replace('/^PO-/', '', $this->po_number).($before > 0 ? '-'.($before + 1) : '');
    }

    /** Units still to come (good units only: defective ones are still owed). */
    public function outstanding(): int
    {
        return (int) $this->lines->sum(fn (IncomingOrderLine $l) => $l->outstanding());
    }
}
