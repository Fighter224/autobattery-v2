{{-- Accounting's profit and loss on paper (ProfitLoss::paper). --}}
@php
    $money = fn ($v) => $v === null ? '—' : ($v < 0 ? '−' : '').number_format(abs((float) $v), 2);
    $loss = ($pl['net_profit'] ?? 0) < 0;
@endphp
@include('documents.style')
<style>
    .ab-doc table.ab-lines tr.is-stock td:first-child, .ab-doc table.ab-lines tr.is-cost td:first-child { padding-left: 24px; }
    .ab-doc table.ab-lines tr.is-sales td, .ab-doc table.ab-lines tr.is-total td, .ab-doc table.ab-lines tr.is-subtotal td, .ab-doc table.ab-lines tr.is-net td { font-weight: 700; }
    .ab-doc table.ab-lines tr.is-net td { border-top-width: 2px; font-size: 15px; }
</style>
<div class="ab-doc">
    <div class="ab-top">
        <div class="ab-brand">
            <div class="ab-logo">@include('filament.logo')</div>
            <div>
                <div class="ab-company">AutoBattery</div>
                <div>Accounting department</div>
            </div>
        </div>
        <div class="ab-title">
            <h1>Profit and loss</h1>
            <div class="ab-no">{{ $label }}</div>
            <div>{{ $branchId ? $branches[$branchId] : 'All branches' }}</div>
        </div>
    </div>

    <p style="margin:16px 0">{{ $start->format('d M Y') }} to {{ $end->format('d M Y') }}, compared with {{ $beforeLabel }}. Amounts in RM.</p>

    @if ($pl['missing'])
        <p class="ab-strong">Not complete: {{ collect($pl['missing'])->keys()->map(fn ($s) => \App\Support\Systems::label($s))->join(' and ') }} did not answer, so net profit is not shown.</p>
    @endif

    <table class="ab-lines">
        <thead><tr><th>Item</th><th class="ab-r">Amount</th><th class="ab-r">% of sales</th><th class="ab-r">{{ $beforeLabel }}</th><th class="ab-r">Change</th></tr></thead>
        <tbody>
            @foreach ($rows as $row)
                <tr class="is-{{ $row['kind'] }}">
                    <td>{{ $row['kind'] === 'net' && $loss ? 'Net loss' : $row['name'] }}</td>
                    <td class="ab-r">{{ $money($row['now']) }}</td>
                    <td class="ab-r">{{ $row['share'] === null ? '—' : ($row['share'] < 0 ? '−' : '').number_format(abs($row['share']), 1).'%' }}</td>
                    <td class="ab-r">{{ $money($row['then']) }}</td>
                    <td class="ab-r">{{ $row['now'] === null || $row['then'] === null ? '—' : $money(round($row['now'] - $row['then'], 2)) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="ab-small" style="margin-top:14px">
        Batteries count as a cost when they are sold, not when they are bought. Only approved running costs are counted.
        @if ($waiting['count'])
            Waiting for approval and not counted: {{ $waiting['count'] }} {{ $waiting['count'] === 1 ? 'expense' : 'expenses' }}, RM {{ $money($waiting['total']) }}.
        @endif
    </div>

    <div class="ab-sign"><div>Prepared by</div><div>Approved by</div></div>
    <div class="ab-foot">AutoBattery · Profit and loss · Printed {{ $time }}</div>
</div>
