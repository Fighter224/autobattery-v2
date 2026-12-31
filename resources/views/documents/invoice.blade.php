@php
    use App\Link\Refs;
    use App\Systems\Sales\Models\Invoice;
    use App\Systems\Sales\Models\Payment;

    /** @var Invoice $invoice */
    $branch = Refs::get('sales', 'location', $invoice->location_ref);
    $rm = fn ($v) => 'RM '.number_format((float) $v, 2);
    $balance = $invoice->status === 'cancelled' ? 0 : $invoice->balance();
    $status = match (true) {
        $invoice->status === 'cancelled' => 'Cancelled',
        $invoice->status === 'draft' => 'Draft',
        $balance <= 0 => 'Paid',
        (float) $invoice->paid_total > 0 => 'Part paid',
        default => 'Unpaid',
    };
    $print ??= false;
@endphp
@include('documents.style')
<div class="ab-doc">
    @unless ($print)
        <a class="ab-print" href="{{ route('documents.print', ['system' => 'sales', 'type' => 'invoice', 'id' => $invoice->id]) }}" target="_blank">Print</a>
    @endunless

    <div class="ab-top">
        <div class="ab-brand">
            <div class="ab-logo">@include('filament.logo')</div>
            <div>
                <div class="ab-company">AutoBattery</div>
                <div>{{ $branch?->name ?? 'Branch' }}@if ($city = $branch?->payload['city'] ?? null), {{ $city }}@endif</div>
                @if ($branch?->code)<div class=" ab-small">Branch code {{ $branch->code }}</div>@endif
            </div>
        </div>
        <div class="ab-title">
            <h1>Invoice</h1>
            <div class="ab-no">{{ $invoice->invoice_number }}</div>
            <div>{{ $status }}</div>
        </div>
    </div>

    <div class="ab-meta">
        <div>
            <div class="ab-label">Bill to</div>
            <div class="ab-strong">{{ $invoice->customer?->name ?? 'Walk-in customer' }}</div>
            @if ($invoice->customer?->phone)<div>{{ $invoice->customer->phone }}</div>@endif
            @if ($invoice->customer?->email)<div>{{ $invoice->customer->email }}</div>@endif
        </div>
        <div>
            <div class="ab-label">Vehicle</div>
            @if ($invoice->vehicle)
                <div class="ab-strong">{{ $invoice->vehicle->plate_number }}</div>
                <div>{{ trim($invoice->vehicle->car_brand.' '.$invoice->vehicle->car_model.' '.($invoice->vehicle->year ?? '')) }}</div>
            @else
                <div>Counter sale</div>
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
                <th class="ab-r">Qty</th>
                <th class="ab-r">Unit price</th>
                <th class="ab-r">Discount</th>
                <th class="ab-r">Amount</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($invoice->items as $i => $item)
                <tr>
                    <td class="ab-c">{{ $i + 1 }}</td>
                    <td>
                        <div class="ab-strong">{{ $item->description }}</div>
                        @if (strcasecmp($item->sku, $item->description) !== 0)<div class="ab-small">{{ $item->sku }}</div>@endif
                        <div class="ab-small">
                            @if ($item->warranty)
                                Warranty: {{ $item->warranty->name }}@if ($item->warranty_expires_at), valid until {{ $item->warranty_expires_at->format('d M Y') }}@endif<br>{{ $item->warranty->terms }}
                            @else
                                No warranty
                            @endif
                        </div>
                    </td>
                    <td class="ab-r">{{ $item->quantity }}</td>
                    <td class="ab-r">{{ $rm($item->unit_price) }}</td>
                    <td class="ab-r">{{ (float) $item->discount > 0 ? '- '.$rm($item->discount) : '—' }}</td>
                    <td class="ab-r ab-strong">{{ $rm($item->net_amount) }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="ab-c">No items.</td></tr>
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
            <tr><td>Subtotal</td><td class="ab-r">{{ $rm($invoice->subtotal) }}</td></tr>
            @if ((float) $invoice->discount_total > 0)
                <tr><td>Discount</td><td class="ab-r">- {{ $rm($invoice->discount_total) }}</td></tr>
            @endif
            <tr class="ab-grand"><td>Total</td><td class="ab-r">{{ $rm($invoice->net_total) }}</td></tr>
            <tr><td>Paid</td><td class="ab-r">{{ $rm($invoice->paid_total) }}</td></tr>
            @if ($invoice->status !== 'cancelled')
                <tr class="{{ $balance > 0 ? 'ab-due' : 'ab-done' }}"><td>{{ $balance > 0 ? 'Balance due' : 'Fully paid' }}</td><td class="ab-r">{{ $rm($balance) }}</td></tr>
            @endif
        </table>
    </div>

    <div class="ab-foot">Please keep this invoice for warranty claims.</div>
</div>
