<?php

namespace App\Link;

use App\Backup\Schedule;
use App\Models\Logins\HqUser;
use App\Systems\Hq\Models\Location;
use App\Systems\Inventory\Models\Delivery;
use App\Systems\Inventory\Models\DeliveryLine;
use App\Systems\Inventory\Models\Product;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\PurchaseOrderLine;
use App\Systems\Procurement\Models\Receipt;
use App\Systems\Procurement\Models\Supplier;
use App\Systems\Procurement\Models\SupplierProduct;

/** The lists a system shares with the others. Each record: id, code, name, active, payload. */
final class Feeds
{
    public static function locations(): array
    {
        return Location::query()->orderBy('code')->get()->map(fn (Location $l) => [
            'id' => $l->id, 'code' => $l->code, 'name' => $l->name, 'active' => $l->active,
            'payload' => ['location_type' => $l->location_type, 'city' => $l->city],
        ])->all();
    }

    /** People who can sign in, for the bell (who gets a message) and for names. Never the password. */
    public static function staff(): array
    {
        return HqUser::query()->with('location')->orderBy('id')->get()->map(function (HqUser $u) {
            $about = StaffLogins::about($u);

            return ['id' => (string) $u->id, 'code' => $u->email, 'name' => $u->name, 'active' => $u->active,
                'payload' => ['role' => $about['role'], 'is_admin' => $about['is_admin'], 'location_id' => $about['location_id'], 'stamp' => $about['stamp']]];
        })->all();
    }

    public static function products(): array
    {
        return Product::query()->orderBy('sku')->get()->map(fn (Product $p) => [
            'id' => $p->id, 'code' => $p->sku, 'name' => $p->name, 'active' => $p->active,
            'payload' => ['brand' => $p->brand, 'series' => $p->series, 'size' => $p->size,
                'selling_price' => (string) $p->selling_price, 'description' => $p->description],
        ])->all();
    }

    public static function suppliers(): array
    {
        return Supplier::query()->orderBy('name')->get()->map(fn (Supplier $s) => [
            'id' => $s->id, 'code' => null, 'name' => $s->name, 'active' => $s->active,
            'payload' => ['phone' => $s->phone, 'email' => $s->email, 'payment_terms_days' => $s->payment_terms_days],
        ])->all();
    }

    /** What each battery costs now, for Inventory to set selling prices: the highest cost among the suppliers it can be ordered from. */
    public static function costs(): array
    {
        return SupplierProduct::with('supplier')->current()->get()->groupBy('product_ref')->map(function ($prices, string $productId) {
            $highest = $prices->sortByDesc(fn (SupplierProduct $p) => (float) $p->unit_cost)->first();

            return ['id' => $productId, 'code' => null, 'name' => 'Cost', 'active' => true,
                'payload' => ['unit_cost' => (string) $highest->unit_cost, 'supplier' => $highest->supplier->name]];
        })->values()->all();
    }

    /** Orders sent to suppliers, for Inventory to receive: every open one and the newest 500 that ended. */
    public static function orders(): array
    {
        $placed = fn () => PurchaseOrder::with(['supplier', 'lines'])->whereNotNull('ordered_at')->orderByDesc('ordered_at');
        $open = ['ordered', 'partially_received'];

        return $placed()->whereIn('status', $open)->get()->concat($placed()->whereNotIn('status', $open)->limit(500)->get())->map(fn (PurchaseOrder $o) => [
            'id' => $o->id, 'code' => $o->po_number, 'name' => $o->po_number, 'active' => in_array($o->status, $open, true),
            'payload' => ['supplier_name' => $o->supplier->name, 'location_id' => $o->location_ref, 'status' => $o->status, 'ordered_at' => $o->ordered_at->toDateTimeString(),
                'expected_at' => $o->expected_at?->toDateString(), 'closed_at' => $o->closed_at?->toDateTimeString(),
                'lines' => $o->lines->map(fn (PurchaseOrderLine $l) => ['line_id' => $l->id, 'product_id' => $l->product_ref, 'ordered_qty' => $l->ordered_qty,
                    'received_qty' => $l->received_qty, 'unit_cost' => (string) $l->unit_cost])->all()],
        ])->all();
    }

    /** The goods received notes asked for, for the bills in Accounting. What was in them is Inventory's: see deliveries(). */
    public static function receipts(array $ids): array
    {
        return Receipt::with('purchaseOrder.supplier')->whereIn('id', self::ids($ids))->get()->map(fn (Receipt $r) => [
            'id' => $r->id, 'code' => $r->receipt_number, 'name' => $r->receipt_number, 'active' => true,
            'payload' => ['receipt_number' => $r->receipt_number, 'po_number' => $r->purchaseOrder->po_number, 'supplier_name' => $r->purchaseOrder->supplier->name,
                'payment_terms_days' => $r->purchaseOrder->supplier->payment_terms_days, 'location_name' => Refs::name('procurement', 'location', $r->purchaseOrder->location_ref),
                'supplier_document' => $r->supplier_document, 'received_at' => $r->received_at->toDateString()],
        ])->all();
    }

    /** The deliveries asked for, with what was counted. A delivery has the same id as its goods received note. */
    public static function deliveries(array $ids): array
    {
        return Delivery::with('lines.product')->whereIn('id', self::ids($ids))->get()->map(fn (Delivery $d) => [
            'id' => $d->id, 'code' => $d->supplier_document, 'name' => $d->supplier_document, 'active' => true,
            'payload' => ['lines' => $d->lines->map(fn (DeliveryLine $l) => self::deliveryLine($l))->all()],
        ])->all();
    }

    /** Every delivery line with defective units, for Procurement's Defects page. */
    public static function defects(): array
    {
        return DeliveryLine::with(['delivery', 'product'])->where('defective_qty', '>', 0)->get()->map(fn (DeliveryLine $l) => [
            'id' => $l->id, 'code' => $l->product->sku, 'name' => $l->product->name, 'active' => true,
            'payload' => ['delivery_id' => $l->delivery_id, 'received_at' => $l->delivery->received_at->toDateTimeString()] + self::deliveryLine($l),
        ])->all();
    }

    private static function deliveryLine(DeliveryLine $l): array
    {
        return ['id' => $l->id, 'line_id' => $l->purchase_order_line_ref, 'product_id' => $l->product_id, 'sku' => $l->product->sku, 'product_name' => $l->product->name,
            'good_qty' => $l->good_qty, 'defective_qty' => $l->defective_qty, 'defect_reason' => $l->defect_reason, 'unit_cost' => (string) $l->unit_cost, 'will_replace' => $l->will_replace];
    }

    /** @return list<string> */
    private static function ids(array $ids): array
    {
        return array_slice(array_values(array_filter($ids, 'is_string')), 0, 500);
    }

    /** When each system backs itself up and how long HQ keeps the files (set at HQ). */
    public static function backupSchedules(): array
    {
        return Schedule::feed();
    }
}
