@php
    use App\Link\Refs;
    use App\Support\Systems;
    use App\Systems\Sales\Models\Invoice;
    use App\Systems\Sales\Models\Payment;

    /** @var Invoice $invoice */
    $branch = Refs::get('sales', 'location', $invoice->location_ref);
    $rm = fn ($v) => 'RM '.number_format((float) $v, 2);
    $balance = $invoice->status === 'cancelled' ? 0 : $invoice->balance();
    [$stamp, $stampColour] = match (true) {
        $invoice->status === 'cancelled' => ['Cancelled', 'ab-red'],
        $invoice->status === 'draft' => ['Draft', 'ab-gray'],
        $balance <= 0 => ['Paid', 'ab-green'],
        (float) $invoice->paid_total > 0 => ['Part paid', 'ab-amber'],
        default => ['Unpaid', 'ab-red'],
    };
    $print ??= false;
@endphp
@include('documents.style')
<div class="ab-doc" style="--ab-accent: {{ Systems::colour('sales') }}">
    @unless ($print)
        <a class="ab-print" href="{{ route('documents.print', ['system' => 'sales', 'type' => 'invoice', 'id' => $invoice->id]) }}" target="_blank">Print</a>
    @endunless
    <div class="ab-stamp {{ $stampColour }}">{{ $stamp }}</div>

    <div class="ab-top">
        <div class="ab-brand">
            <div class="ab-logo">AB</div>
            <div>
                <div class="ab-company">AutoBattery</div>
                <div class="ab-muted">{{ $branch?->name ?? 'Branch' }}@if ($city = $branch?->payload['city'] ?? null), {{ $city }}@endif</div>
                @if ($branch?->code)<div class="ab-muted ab-small">Branch code {{ $branch->code }}</div>@endif
            </div>
        </div>
        <div class="ab-title">
            <h1>Invoice</h1>
            <div class="ab-no">{{ $invoice->invoice_number }}</div>
            <div class="ab-muted">{{ Invoice::STATUSES[$invoice->status] }}</div>
        </div>
    </div>

    <div class="ab-meta">
        <div>
            <div class="ab-label">Bill to</div>
            <div class="ab-strong">{{ $invoice->customer?->name ?? 'Walk-in customer' }}</div>
            @if ($invoice->customer?->phone)<div>{{ $invoice->customer->phone }}</div>@endif
            @if ($invoice->customer?->email)<div class="ab-muted">{{ $invoice->customer->email }}</div>@endif
        </div>
        <div>
            <div class="ab-label">Vehicle</div>
            @if ($invoice->vehicle)
                <div class="ab-strong">{{ $invoice->vehicle->plate_number }}</div>
                <div>{{ trim($invoice->vehicle->car_brand.' '.$invoice->vehicle->car_model.' '.($invoice->vehicle->year ?? '')) }}</div>
            @else
                <div class="ab-muted">Counter sale</div>
            @endif
        </div>
        <div>
            <div class="ab-label">Invoice date</div>
            <div class="ab-strong">{{ $invoice->issued_at?->format('d M Y, h:i A') ?? 'Not issued yet' }}</div>
            @if ($invoice->completed_at)
                <div class="ab-label" style="margin-top:8px">Completed</div>
                <div>{{ $invoice->completed_at->format('d M Y') }}</div>
            @endif
        </div>
    </div>

    <table class="ab-lines">
        <thead>
            <tr>
                <th class="ab-c" style="width:36px">#</th>
                <th>Item</th>
                <th>Warranty</th>
                <th class="ab-r">Qty</th>
                <th class="ab-r">Unit price</th>
                <th class="ab-r">Discount</th>
                <th class="ab-r">Amount</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($invoice->items as $i => $item)
                <tr>
                    <td class="ab-c ab-muted">{{ $i + 1 }}</td>
                    <td><div class="ab-strong">{{ $item->description }}</div><div class="ab-muted ab-small">{{ $item->sku }}</div></td>
                    <td class="ab-small">
                        @if ($item->warranty_expires_at)
                            Until {{ $item->warranty_expires_at->format('d M Y') }}
                            @if ($item->warranty)<div class="ab-muted">{{ $item->warranty->name }}</div>@endif
                        @else
                            <span class="ab-muted">{{ $item->warranty?->name ?? 'No warranty' }}</span>
                        @endif
                    </td>
                    <td class="ab-r">{{ $item->quantity }}</td>
                    <td class="ab-r">{{ $rm($item->unit_price) }}</td>
                    <td class="ab-r">{{ (float) $item->discount > 0 ? '- '.$rm($item->discount) : '—' }}</td>
                    <td class="ab-r ab-strong">{{ $rm($item->net_amount) }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="ab-c ab-muted">No items.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="ab-bottom">
        <div class="ab-notes">
            @if ($invoice->notes)
                <div class="ab-label">Notes</div>
                <div style="white-space:pre-line">{{ $invoice->notes }}</div>
            @endif
            @if ($invoice->payments->isNotEmpty())
                <div class="ab-label" style="margin-top:14px">Payments received</div>
                @foreach ($invoice->payments->sortBy('paid_at') as $p)
                    <div class="ab-small">{{ $p->paid_at?->format('d M Y') }} · {{ Payment::METHODS[$p->method] ?? $p->method }}@if ($p->reference_no) · Ref {{ $p->reference_no }}@endif · <span class="ab-strong">{{ $rm($p->amount) }}</span></div>
                @endforeach
            @endif
        </div>
        <table class="ab-totals">
            <tr><td class="ab-muted">Subtotal</td><td class="ab-r">{{ $rm($invoice->subtotal) }}</td></tr>
            @if ((float) $invoice->discount_total > 0)
                <tr><td class="ab-muted">Discount</td><td class="ab-r">- {{ $rm($invoice->discount_total) }}</td></tr>
            @endif
            <tr class="ab-grand"><td>Total</td><td class="ab-r">{{ $rm($invoice->net_total) }}</td></tr>
            <tr><td class="ab-muted">Paid</td><td class="ab-r">{{ $rm($invoice->paid_total) }}</td></tr>
            @if ($invoice->status !== 'cancelled')
                <tr class="{{ $balance > 0 ? 'ab-due' : 'ab-done' }}"><td>{{ $balance > 0 ? 'Balance due' : 'Fully paid' }}</td><td class="ab-r">{{ $rm($balance) }}</td></tr>
            @endif
        </table>
    </div>

    <div class="ab-foot">Thank you for your business. This is a computer-generated invoice; no signature is required.<br>Please keep this invoice for warranty claims.</div>
</div>
