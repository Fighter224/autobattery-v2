@php
    use App\Link\Refs;
    use App\Support\Systems;
    use App\Systems\Accounting\Models\SupplierBill;
    use App\Systems\Accounting\Models\SupplierPayment;

    /** @var SupplierBill $bill  Either bill of a delivery opens the same page: the goods bill and the defect record together. */
    $receipt = $bill->receipt_ref ? Refs::get('accounting', 'receipt', $bill->receipt_ref) : null;
    $p = $receipt?->payload ?? [];
    $siblings = $bill->receipt_ref
        ? SupplierBill::with('payments')->where('receipt_ref', $bill->receipt_ref)->where('status', '!=', 'void')->get()
        : collect([$bill]);
    $goods = $siblings->firstWhere('kind', 'goods') ?? ($bill->kind === 'goods' ? $bill : null);
    $defect = $siblings->firstWhere('kind', 'defects') ?? ($bill->kind === 'defects' ? $bill : null);
    $lines = $p['lines'] ?? [];
    $rm = fn ($v) => 'RM '.number_format((float) $v, 2);
    $supplier = Refs::get('accounting', 'supplier', $bill->supplier_ref);
    $toPay = $goods ? $goods->outstanding() : 0;
    [$stamp, $stampColour] = match ($goods?->status) {
        'paid' => ['Paid', 'ab-green'],
        'partial' => ['Part paid', 'ab-amber'],
        'void' => ['Void', 'ab-gray'],
        'unpaid' => ['Unpaid', 'ab-red'],
        default => ['Record', 'ab-gray'],
    };
    $payments = $goods?->payments?->sortBy('paid_at') ?? collect();
    $print ??= false;
@endphp
@include('documents.style')
<style>
    .ab-doc .ab-two { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-top: 20px; }
    .ab-doc .ab-box { border: 1px solid #e5e7eb; border-radius: 10px; padding: 14px 16px; }
    .ab-doc .ab-box.ab-pay { border-color: #93c5fd; background: #eff6ff; }
    .ab-doc .ab-box.ab-rec { border-color: #fecaca; background: #fff7f7; }
    .ab-doc .ab-box h3 { margin: 0 0 2px; font-size: 13px; font-weight: 800; text-transform: uppercase; letter-spacing: .6px; }
    .ab-doc .ab-box .ab-big { font-size: 22px; font-weight: 800; margin: 6px 0 8px; }
    .ab-doc .ab-box table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
    .ab-doc .ab-box td { padding: 3px 0; }
    .ab-doc .ab-pill { display: inline-block; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 999px; }
    .ab-doc .ab-pill.ab-p-red { background: #fee2e2; color: #b91c1c; } .ab-doc .ab-pill.ab-p-green { background: #d1fae5; color: #047857; }
    .ab-doc .ab-pill.ab-p-amber { background: #fef3c7; color: #b45309; } .ab-doc .ab-pill.ab-p-gray { background: #f3f4f6; color: #4b5563; }
    .ab-doc tr.ab-defrow td { background: #fff7f7; }
    @media (max-width: 700px) { .ab-doc .ab-two { grid-template-columns: 1fr; } }
</style>
<div class="ab-doc" style="--ab-accent: {{ Systems::colour('accounting') }}">
    @unless ($print)
        <a class="ab-print" href="{{ route('documents.print', ['system' => 'accounting', 'type' => 'supplier-bill', 'id' => $bill->id]) }}" target="_blank">Print</a>
    @endunless
    <div class="ab-stamp {{ $stampColour }}">{{ $stamp }}</div>

    <div class="ab-top">
        <div class="ab-brand">
            <div class="ab-logo">AB</div>
            <div>
                <div class="ab-company">AutoBattery</div>
                <div class="ab-muted">Accounting · accounts payable</div>
            </div>
        </div>
        <div class="ab-title">
            <h1>Supplier bill</h1>
            <div class="ab-no">{{ $goods?->bill_number ?? $bill->bill_number }}</div>
            @if ($receipt)<div class="ab-muted">For delivery {{ $p['receipt_number'] ?? $receipt->code }}@if (! empty($p['po_number'])) · {{ $p['po_number'] }}@endif</div>@endif
        </div>
    </div>

    <div class="ab-meta">
        <div>
            <div class="ab-label">Supplier</div>
            <div class="ab-strong">{{ $supplier?->name ?? ($p['supplier_name'] ?? '—') }}</div>
            @if ($phone = $supplier?->payload['phone'] ?? null)<div>{{ $phone }}</div>@endif
            @if ($terms = $p['payment_terms_days'] ?? ($supplier?->payload['payment_terms_days'] ?? null))<div class="ab-muted">Pays in {{ $terms }} days</div>@endif
        </div>
        <div>
            <div class="ab-label">Delivered to</div>
            <div class="ab-strong">{{ $p['location_name'] ?? '—' }}</div>
            @if (! empty($p['received_at']))<div>Received {{ \Illuminate\Support\Carbon::parse($p['received_at'])->format('d M Y') }}</div>@endif
            @if (! empty($p['supplier_document']))<div class="ab-muted">Supplier document {{ $p['supplier_document'] }}</div>@endif
        </div>
        <div>
            <div class="ab-label">Bill date</div>
            <div class="ab-strong">{{ ($goods ?? $bill)->bill_date?->format('d M Y') }}</div>
            @if ($goods)
                <div class="ab-label" style="margin-top:8px">Due date</div>
                <div class="{{ in_array($goods->status, ['unpaid', 'partial'], true) && $goods->due_date?->isPast() ? 'ab-neg ab-strong' : '' }}">
                    {{ $goods->due_date?->format('d M Y') }}@if (in_array($goods->status, ['unpaid', 'partial'], true) && $goods->due_date?->isPast()) · overdue @endif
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
                    <th class="ab-r">Not paid</th>
                    <th>Defect</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lines as $i => $l)
                    <tr class="{{ ($l['defective_qty'] ?? 0) > 0 ? 'ab-defrow' : '' }}">
                        <td class="ab-c ab-muted">{{ $i + 1 }}</td>
                        @php([$code, $name] = str_contains($l['product_name'] ?? '', ' · ') ? explode(' · ', $l['product_name'], 2) : [null, $l['product_name'] ?? 'Product'])
                        <td><div class="ab-strong">{{ $name }}</div>@if ($code)<div class="ab-muted ab-small">{{ $code }}</div>@endif</td>
                        <td class="ab-r">{{ $rm($l['unit_cost'] ?? 0) }}</td>
                        <td class="ab-r">{{ $l['good_qty'] ?? 0 }}</td>
                        <td class="ab-r ab-strong">{{ $rm(($l['good_qty'] ?? 0) * (float) ($l['unit_cost'] ?? 0)) }}</td>
                        <td class="ab-r {{ ($l['defective_qty'] ?? 0) > 0 ? 'ab-neg ab-strong' : 'ab-muted' }}">{{ $l['defective_qty'] ?? 0 }}</td>
                        <td class="ab-r {{ ($l['defective_qty'] ?? 0) > 0 ? 'ab-neg' : 'ab-muted' }}">{{ ($l['defective_qty'] ?? 0) > 0 ? $rm($l['defective_qty'] * (float) $l['unit_cost']) : '—' }}</td>
                        <td class="ab-small">{{ $l['defect_reason'] ?? '' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <table class="ab-lines">
            <thead><tr><th>Description</th><th class="ab-r">Amount</th></tr></thead>
            <tbody><tr><td>{{ $bill->receipt_ref ? 'Goods delivered' : 'Bill not from a delivery (entered by hand)' }}</td><td class="ab-r ab-strong">{{ $rm($bill->amount) }}</td></tr></tbody>
        </table>
    @endif

    <div class="ab-two">
        @if ($goods)
            @php($pill = ['paid' => 'ab-p-green', 'partial' => 'ab-p-amber', 'void' => 'ab-p-gray'][$goods->status] ?? 'ab-p-red')
            <div class="ab-box ab-pay">
                <h3>Goods bill · to pay</h3>
                <div class="ab-muted ab-small">{{ $goods->bill_number }} <span class="ab-pill {{ $pill }}">{{ SupplierBill::STATUSES[$goods->status] }}</span></div>
                <div class="ab-big">{{ $rm($goods->amount) }}</div>
                <table>
                    <tr><td class="ab-muted">Paid</td><td class="ab-r">{{ $rm($goods->paid_amount) }}</td></tr>
                    <tr><td class="ab-strong">{{ $toPay > 0 ? 'Balance due' : 'Nothing left to pay' }}</td><td class="ab-r ab-strong {{ $toPay > 0 ? 'ab-neg' : 'ab-pos' }}">{{ $rm($toPay) }}</td></tr>
                    <tr><td class="ab-muted">Due</td><td class="ab-r">{{ $goods->due_date?->format('d M Y') }}</td></tr>
                </table>
            </div>
        @endif
        @if ($defect)
            <div class="ab-box ab-rec">
                <h3>Defect record · not to pay</h3>
                <div class="ab-muted ab-small">{{ $defect->bill_number }} <span class="ab-pill ab-p-gray">{{ SupplierBill::STATUSES[$defect->status] ?? 'Record' }}</span></div>
                <div class="ab-big ab-neg">{{ $rm($defect->amount) }}</div>
                <div class="ab-small">Defective units were not put into stock and are <span class="ab-strong">not paid for</span>. They go back to the supplier, who still owes replacements on the purchase order.</div>
            </div>
        @elseif ($goods && $lines)
            <div class="ab-box">
                <h3>Defect record</h3>
                <div class="ab-big ab-pos">None</div>
                <div class="ab-small ab-muted">Every unit in this delivery was good.</div>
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
                <div class="ab-small ab-muted">None yet.</div>
            @endif
        </div>
        <table class="ab-totals">
            @if ($lines)
                <tr><td class="ab-muted">Delivered value</td><td class="ab-r">{{ $rm((float) ($goods?->amount ?? 0) + (float) ($defect?->amount ?? 0)) }}</td></tr>
                <tr><td class="ab-muted">Less defective (not paid)</td><td class="ab-r ab-neg">- {{ $rm($defect?->amount ?? 0) }}</td></tr>
            @endif
            <tr class="ab-grand"><td>Amount payable</td><td class="ab-r">{{ $rm($goods?->amount ?? 0) }}</td></tr>
            <tr><td class="ab-muted">Paid</td><td class="ab-r">{{ $rm($goods?->paid_amount ?? 0) }}</td></tr>
            @if ($goods && $goods->status !== 'void')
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
