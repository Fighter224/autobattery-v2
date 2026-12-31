@php
    use App\Link\Refs;
    use App\Systems\Accounting\Models\SupplierBill;
    use App\Systems\Accounting\Models\SupplierPayment;

    /** @var SupplierBill $bill */
    $receipt = $bill->receipt_ref ? Refs::get('accounting', 'receipt', $bill->receipt_ref) : null;
    $p = $receipt?->payload ?? [];
    $lines = $bill->receipt_ref ? (Refs::get('accounting', 'delivery', $bill->receipt_ref)?->payload['lines'] ?? []) : []; // counted by Inventory
    $defective = collect($lines)->sum('defective_qty');
    $notCharged = collect($lines)->sum(fn ($l) => ($l['defective_qty'] ?? 0) * (float) ($l['unit_cost'] ?? 0));
    $noReplacement = collect($lines)->filter(fn ($l) => ! ($l['will_replace'] ?? true))->sum('defective_qty');
    $rm = fn ($v) => 'RM '.number_format((float) $v, 2);
    $supplier = Refs::get('accounting', 'supplier', $bill->supplier_ref);
    $toPay = $bill->outstanding();
    $status = SupplierBill::STATUSES[$bill->status];
    $payments = $bill->loadMissing('payments')->payments->sortBy('paid_at');
    $print ??= false;
@endphp
@include('documents.style')
<style>
    .ab-doc .ab-two { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-top: 20px; }
    .ab-doc .ab-box { border: 1px solid #000; padding: 12px 14px; }
    .ab-doc .ab-box h3 { margin: 0 0 2px; font-size: 13px; font-weight: 700; }
    .ab-doc .ab-box .ab-big { font-size: 17px; font-weight: 700; margin: 4px 0 6px; }
    .ab-doc .ab-box table { width: 100%; border-collapse: collapse; }
    .ab-doc .ab-box td { padding: 2px 0; }
    @media (max-width: 700px) { .ab-doc .ab-two { grid-template-columns: 1fr; } }
</style>
<div class="ab-doc">
    @unless ($print)
        <a class="ab-print" href="{{ route('documents.print', ['system' => 'accounting', 'type' => 'supplier-bill', 'id' => $bill->id]) }}" target="_blank">Print</a>
    @endunless

    <div class="ab-top">
        <div class="ab-brand">
            <div class="ab-logo">@include('filament.logo')</div>
            <div>
                <div class="ab-company">AutoBattery</div>
                <div>Accounting · accounts payable</div>
            </div>
        </div>
        <div class="ab-title">
            <h1>Supplier bill</h1>
            <div class="ab-no">{{ $bill->bill_number }}</div>
            <div>{{ $status }}</div>
            @if ($receipt)<div>For delivery {{ $p['receipt_number'] ?? $receipt->code }}@if (! empty($p['po_number'])) · {{ $p['po_number'] }}@endif</div>@endif
        </div>
    </div>

    <div class="ab-meta">
        <div>
            <div class="ab-label">Supplier</div>
            <div class="ab-strong">{{ $supplier?->name ?? $p['supplier_name'] ?? Refs::name('accounting', 'supplier', $bill->supplier_ref) }}</div>
            @if ($phone = $supplier?->payload['phone'] ?? null)<div>{{ $phone }}</div>@endif
            @if ($terms = $p['payment_terms_days'] ?? ($supplier?->payload['payment_terms_days'] ?? null))<div>Pays in {{ $terms }} days</div>@endif
        </div>
        <div>
            <div class="ab-label">Delivered to</div>
            <div class="ab-strong">{{ $p['location_name'] ?? '—' }}</div>
            @if (! empty($p['received_at']))<div>Received {{ \Illuminate\Support\Carbon::parse($p['received_at'])->format('d M Y') }}</div>@endif
            @if (! empty($p['supplier_document']))<div>Supplier document {{ $p['supplier_document'] }}</div>@endif
        </div>
        <div>
            <div class="ab-label">Bill date</div>
            <div class="ab-strong">{{ $bill->bill_date?->format('d M Y') }}</div>
            @if ($bill->due_date)
                <div class="ab-label" style="margin-top:8px">Due date</div>
                <div class="{{ in_array($bill->status, ['unpaid', 'partial'], true) && $bill->due_date?->isPast() ? ' ab-strong' : '' }}">
                    {{ $bill->due_date?->format('d M Y') }}@if (in_array($bill->status, ['unpaid', 'partial'], true) && $bill->due_date?->isPast()) · overdue @endif
                </div>
            @endif
        </div>
    </div>

    @if ($lines)
        <table class="ab-lines">
            <thead>
                <tr>
                    <th class="ab-c" style="width:36px">#</th>
                    <th>Product</th>
                    <th class="ab-r">Unit cost</th>
                    <th class="ab-r">Good</th>
                    <th class="ab-r">To pay</th>
                    <th class="ab-r">Defective</th>
                    <th class="ab-r">Not charged</th>
                    <th>Defect</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lines as $i => $l)
                    <tr>
                        <td class="ab-c">{{ $i + 1 }}</td>
                        <td><div class="ab-strong">{{ $l['product_name'] }}</div><div class="ab-small">{{ $l['sku'] }}</div></td>
                        <td class="ab-r">{{ $rm($l['unit_cost'] ?? 0) }}</td>
                        <td class="ab-r">{{ $l['good_qty'] ?? 0 }}</td>
                        <td class="ab-r ab-strong">{{ $rm(($l['good_qty'] ?? 0) * (float) ($l['unit_cost'] ?? 0)) }}</td>
                        <td class="ab-r {{ ($l['defective_qty'] ?? 0) > 0 ? ' ab-strong' : '' }}">{{ $l['defective_qty'] ?? 0 }}</td>
                        <td class="ab-r ">{{ ($l['defective_qty'] ?? 0) > 0 ? $rm($l['defective_qty'] * (float) $l['unit_cost']) : '—' }}</td>
                        <td class="ab-small">{{ $l['defect_reason'] ?? '' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <table class="ab-lines">
            <thead><tr><th>Description</th><th class="ab-r">Amount</th></tr></thead>
            <tbody><tr><td>{{ match (true) { ! $bill->receipt_ref => 'Bill not from a delivery (entered by hand)', Refs::isOff('delivery') => 'Goods delivered. Inventory is offline, so the batteries cannot be shown now.', default => 'Goods delivered.' } }}</td><td class="ab-r ab-strong">{{ $rm($bill->amount) }}</td></tr></tbody>
        </table>
    @endif

    <div class="ab-two">
            <div class="ab-box">
                <h3>Good units · to pay</h3>
                <div class=" ab-small">{{ $bill->bill_number }} · {{ SupplierBill::STATUSES[$bill->status] }}</div>
                <div class="ab-big">{{ $rm($bill->amount) }}</div>
                <table>
                    <tr><td>Paid</td><td class="ab-r">{{ $rm($bill->paid_amount) }}</td></tr>
                    <tr><td class="ab-strong">{{ $toPay > 0 ? 'Balance due' : 'Nothing left to pay' }}</td><td class="ab-r ab-strong ">{{ $rm($toPay) }}</td></tr>
                    <tr><td>Due</td><td class="ab-r">{{ $bill->due_date?->format('d M Y') }}</td></tr>
                </table>
            </div>
        @if ($defective > 0)
            <div class="ab-box">
                <h3>Defective units · not charged</h3>
                <div class="ab-big">{{ $defective }} {{ $defective === 1 ? 'unit' : 'units' }} · {{ $rm($notCharged) }}</div>
                <div class="ab-small">Sent back to the supplier and <span class="ab-strong">not in this bill</span>. {{ $noReplacement === 0 ? 'A replacement comes with its own bill.' : ($noReplacement >= $defective ? 'They will not be replaced.' : "$noReplacement of them will not be replaced; replacements for the rest come with their own bill.") }}</div>
            </div>
        @elseif ($lines)
            <div class="ab-box">
                <h3>Defective units</h3>
                <div class="ab-big">None</div>
                <div class="ab-small">Every unit in this delivery was good.</div>
            </div>
        @endif
    </div>

    <div class="ab-bottom">
        <div class="ab-notes">
            @if ($payments->isNotEmpty())
                <div class="ab-label">Payments made</div>
                @foreach ($payments as $pay)
                    <div class="ab-small">{{ $pay->paid_at?->format('d M Y') }} · {{ SupplierPayment::METHODS[$pay->method] ?? $pay->method }}@if ($pay->reference_no) · Ref {{ $pay->reference_no }}@endif · <span class="ab-strong">{{ $rm($pay->amount) }}</span></div>
                @endforeach
            @else
                <div class="ab-label">Payments made</div>
                <div class="ab-small">None yet.</div>
            @endif
        </div>
        <table class="ab-totals">
            @if ($lines)
                <tr><td>Delivered value</td><td class="ab-r">{{ $rm((float) $bill->amount + $notCharged) }}</td></tr>
                <tr><td>Less defective (not charged)</td><td class="ab-r">- {{ $rm($notCharged) }}</td></tr>
            @endif
            <tr class="ab-grand"><td>Amount payable</td><td class="ab-r">{{ $rm($bill->amount) }}</td></tr>
            <tr><td>Paid</td><td class="ab-r">{{ $rm($bill->paid_amount) }}</td></tr>
            @if ($bill->status !== 'void')
                <tr class="{{ $toPay > 0 ? 'ab-due' : 'ab-done' }}"><td>{{ $toPay > 0 ? 'Balance due' : 'Fully paid' }}</td><td class="ab-r">{{ $rm($toPay) }}</td></tr>
            @endif
        </table>
    </div>

    <div class="ab-sign">
        <div>Checked by</div>
        <div>Approved for payment by</div>
    </div>
    <div class="ab-foot">AutoBattery · Accounts payable · Made automatically from goods received in Inventory and Procurement</div>
</div>
