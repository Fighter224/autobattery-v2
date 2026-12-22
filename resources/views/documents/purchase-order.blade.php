@php
    use App\Link\Refs;
    use App\Support\Systems;
    use App\Systems\Procurement\Models\PurchaseOrder;

    /** @var PurchaseOrder $order */
    $place = Refs::get('procurement', 'location', $order->location_ref);
    $supplier = $order->supplier;
    $rm = fn ($v) => 'RM '.number_format((float) $v, 2);
    [$stamp, $stampColour] = match ($order->status) {
        'draft' => ['Draft', 'ab-gray'],
        'ordered' => ['Ordered', 'ab-blue'],
        'partially_received' => ['Part received', 'ab-amber'],
        'received' => ['Received', 'ab-green'],
        'closed' => ['Closed', 'ab-gray'],
        default => ['Cancelled', 'ab-red'],
    };
    $defective = $order->receipts->sum(fn ($r) => (float) $r->defective_cost);
    $print ??= false;
@endphp
@include('documents.style')
<div class="ab-doc" style="--ab-accent: {{ Systems::colour('procurement') }}">
    @unless ($print)
        <a class="ab-print" href="{{ route('documents.print', ['system' => 'procurement', 'type' => 'purchase-order', 'id' => $order->id]) }}" target="_blank">Print</a>
    @endunless
    <div class="ab-stamp {{ $stampColour }}">{{ $stamp }}</div>

    <div class="ab-top">
        <div class="ab-brand">
            <div class="ab-logo">AB</div>
            <div>
                <div class="ab-company">AutoBattery</div>
                <div class="ab-muted">Procurement department</div>
            </div>
        </div>
        <div class="ab-title">
            <h1>Purchase order</h1>
            <div class="ab-no">{{ $order->po_number }}</div>
            <div class="ab-muted">{{ PurchaseOrder::STATUSES[$order->status] }}</div>
        </div>
    </div>

    <div class="ab-meta">
        <div>
            <div class="ab-label">Supplier</div>
            <div class="ab-strong">{{ $supplier?->name }}</div>
            @if ($supplier?->contact)<div>{{ $supplier->contact }}</div>@endif
            @if ($supplier?->phone)<div>{{ $supplier->phone }}</div>@endif
            @if ($supplier?->email)<div class="ab-muted">{{ $supplier->email }}</div>@endif
        </div>
        <div>
            <div class="ab-label">Deliver to</div>
            <div class="ab-strong">{{ $place?->name ?? '—' }}</div>
            @if ($city = $place?->payload['city'] ?? null)<div>{{ $city }}</div>@endif
            @if ($place?->code)<div class="ab-muted ab-small">Location code {{ $place->code }}</div>@endif
        </div>
        <div>
            <div class="ab-label">Order date</div>
            <div class="ab-strong">{{ $order->ordered_at?->format('d M Y') ?? 'Not sent yet' }}</div>
            <div class="ab-label" style="margin-top:8px">Expected delivery</div>
            <div>{{ $order->expected_at?->format('d M Y') ?? '—' }}</div>
            @if ($supplier?->payment_terms_days)
                <div class="ab-label" style="margin-top:8px">Payment terms</div>
                <div>{{ $supplier->payment_terms_days }} days</div>
            @endif
        </div>
    </div>

    <table class="ab-lines">
        <thead>
            <tr>
                <th class="ab-c" style="width:36px">#</th>
                <th>Product</th>
                <th class="ab-r">Ordered</th>
                <th class="ab-r">Received (good)</th>
                <th class="ab-r">Unit cost</th>
                <th class="ab-r">Amount</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($order->lines as $i => $line)
                @php($product = Refs::get('procurement', 'product', $line->product_ref))
                <tr>
                    <td class="ab-c ab-muted">{{ $i + 1 }}</td>
                    <td><div class="ab-strong">{{ $product?->name ?? 'Unknown product' }}</div>@if ($product?->code)<div class="ab-muted ab-small">{{ $product->code }}</div>@endif</td>
                    <td class="ab-r">{{ $line->ordered_qty }}</td>
                    <td class="ab-r {{ $line->received_qty >= $line->ordered_qty ? 'ab-pos' : '' }}">{{ $line->received_qty }}</td>
                    <td class="ab-r">{{ $rm($line->unit_cost) }}</td>
                    <td class="ab-r ab-strong">{{ $rm($line->ordered_qty * (float) $line->unit_cost) }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="ab-c ab-muted">No products.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="ab-bottom">
        <div class="ab-notes">
            @if ($order->closed_reason)
                <div class="ab-label">Closed because</div>
                <div>{{ $order->closed_reason }}</div>
            @endif
            <div class="ab-label" style="margin-top:14px">Instructions to supplier</div>
            <div class="ab-small">Please quote the PO number on your delivery order and invoice. Defective units will be returned and are not paid for; please replace them.</div>
        </div>
        <table class="ab-totals">
            <tr class="ab-grand"><td>Order total</td><td class="ab-r">{{ $rm($order->total()) }}</td></tr>
            <tr><td class="ab-muted">Received (good)</td><td class="ab-r">{{ $rm($order->receipts->sum(fn ($r) => (float) $r->total_cost)) }}</td></tr>
            @if ($defective > 0)
                <tr><td class="ab-muted">Defective (returned)</td><td class="ab-r ab-neg">{{ $rm($defective) }}</td></tr>
            @endif
        </table>
    </div>

    <div class="ab-sign">
        <div>Prepared by</div>
        <div>Approved by</div>
    </div>
    <div class="ab-foot">AutoBattery · Purchase order {{ $order->po_number }} · Printed {{ now()->format('d M Y, h:i A') }}</div>
</div>
