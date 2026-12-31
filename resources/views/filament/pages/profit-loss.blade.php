@php
    $money = fn ($v) => ($v < 0 ? '−' : '').number_format(abs((float) $v), 2);
    $rm = fn ($v) => ($v < 0 ? '−' : '').'RM '.number_format(abs((float) $v), 2);
    $net = $pl['net_profit'];
    $loss = $net !== null && $net < 0;
    $per100 = $net !== null && $pl['revenue'] > 0 ? abs($net) / $pl['revenue'] * 100 : null;

    // "RM 200.00 (12%) more than November 2026", green when that is good. Nothing to say when a figure is missing.
    $against = function (?float $now, ?float $then, bool $moreIsGood = true, bool $percent = true) use ($rm, $beforeLabel) {
        if ($now === null || $then === null) {
            return null;
        }
        $change = round($now - $then, 2);
        if (! $change) {
            return ['tone' => '', 'arrow' => '', 'text' => "Same as $beforeLabel"];
        }
        $share = $percent && $then > 0 ? ' ('.number_format(abs($change) / $then * 100, 0).'%)' : '';

        return ['tone' => ($change > 0) === $moreIsGood ? 'good' : 'bad', 'arrow' => $change > 0 ? '▲' : '▼',
            'text' => $rm(abs($change)).$share.($change > 0 ? ' more' : ' less')." than $beforeLabel"];
    };
    $tiles = [
        ['Sales', $pl['revenue'], 'sales', 'Sales', $against($pl['revenue'], $before['revenue']), null],
        ['Gross profit', $pl['gross_profit'], 'total', null, $against($pl['gross_profit'], $before['gross_profit']),
            $pl['gross_margin'] !== null ? number_format($pl['gross_margin'], 1).'% of sales' : null],
        ['Running costs', $pl['running_costs'], 'cost', null, $against($pl['running_costs'], $before['running_costs'], false), null],
    ];
@endphp
<x-filament-panels::page>
    <style>
        .ab-pl { --sales: #257de0; --stock: #f47230; --cost: #00b894; --ink: #0f172a; --soft: #475569; --rule: #e2e8f0; --good: #15803d; --bad: #b91c1c; display: grid; gap: 1.25rem; color: var(--ink); }
        .ab-pl > *, .ab-pl-top > * { min-width: 0; }
        .ab-pl .num { font-variant-numeric: tabular-nums; white-space: nowrap; }
        .ab-pl .good { color: var(--good); } .ab-pl .bad { color: var(--bad); }
        .ab-pl-card { background: #fff; border: 1px solid var(--rule); border-radius: .9rem; padding: 1.25rem 1.5rem; }
        .ab-pl-bar { display: flex; flex-wrap: wrap; gap: .75rem; align-items: center; }
        .ab-pl-modes { display: inline-flex; padding: .2rem; border: 1px solid #cbd5e1; border-radius: .65rem; background: #fff; }
        .ab-pl-modes button { padding: .35rem .85rem; border-radius: .5rem; font-size: .9rem; font-weight: 500; color: var(--soft); cursor: pointer; }
        .ab-pl-modes button[aria-pressed=true] { background: var(--primary-600); color: #fff; }
        .ab-pl-step { display: inline-flex; align-items: center; gap: .35rem; }
        .ab-pl button:focus-visible, .ab-pl a:focus-visible { outline: 2px solid var(--primary-600); outline-offset: 2px; }
        .ab-pl-end { margin-inline-start: auto; display: flex; gap: .5rem; }
        .ab-pl-top { display: grid; grid-template-columns: minmax(0, 1.25fr) minmax(0, 2fr); gap: 1.25rem; }
        .ab-pl-net { display: flex; flex-direction: column; justify-content: center; gap: .35rem; border-inline-start: 5px solid var(--good); }
        .ab-pl-net.is-loss { border-inline-start-color: var(--bad); } .ab-pl-net.is-unknown { border-inline-start-color: #94a3b8; }
        .ab-pl-net h2 { font-size: .95rem; font-weight: 600; color: var(--soft); }
        .ab-pl-net .big { font-size: clamp(1.7rem, 2.6vw, 2.4rem); font-weight: 700; line-height: 1.15; letter-spacing: -.02em; }
        .ab-pl-tiles { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); padding: 0; }
        .ab-pl-tiles > div { padding: 1.25rem; } .ab-pl-tiles > div + div { border-inline-start: 1px solid var(--rule); }
        .ab-pl-tiles h3 { display: flex; align-items: center; gap: .45rem; font-size: .9rem; font-weight: 600; color: var(--soft); }
        .ab-pl-tiles .value { margin: .3rem 0; font-size: 1.3rem; font-weight: 650; letter-spacing: -.01em; }
        .ab-pl small, .ab-pl .note { font-size: .85rem; line-height: 1.45; color: var(--soft); } .ab-pl small { display: block; }
        .ab-pl small.good { color: var(--good); } .ab-pl small.bad { color: var(--bad); }
        .ab-pl i.dot { flex: none; width: .65rem; height: .65rem; border-radius: 3px; background: #334155; }
        .ab-pl i.sales { background: var(--sales); } .ab-pl i.stock { background: var(--stock); } .ab-pl i.cost { background: var(--cost); }
        .ab-pl-alert { border: 1px solid #fecdd3; background: #fff1f2; border-radius: .9rem; padding: 1rem 1.25rem; }
        .ab-pl-alert strong { color: #9f1239; }
        .ab-pl-wait { display: inline-block; margin-top: .4rem; font-size: .85rem; line-height: 1.45; color: #92400e; }
        .ab-pl-wait:hover { text-decoration: underline; text-underline-offset: 2px; }
        .ab-pl-title { display: flex; flex-wrap: wrap; justify-content: space-between; gap: .25rem 1rem; align-items: baseline; margin-bottom: .75rem; }
        .ab-pl-title h2 { font-size: 1.05rem; font-weight: 650; }
        .ab-pl table { width: 100%; border-collapse: collapse; font-size: .95rem; }
        .ab-pl th, .ab-pl td { padding: .55rem .5rem; text-align: end; font-weight: 400; } .ab-pl th:first-child { text-align: start; padding-inline-start: 0; }
        .ab-pl td:last-child, .ab-pl thead th:last-child { padding-inline-end: 0; }
        .ab-pl thead th { font-size: .82rem; font-weight: 600; color: var(--soft); border-bottom: 1px solid #cbd5e1; vertical-align: bottom; }
        .ab-pl tbody tr + tr > * { border-top: 1px solid #f1f5f9; }
        .ab-pl .is-sales th, .ab-pl .is-subtotal > *, .ab-pl .is-total > * { font-weight: 600; }
        .ab-pl .is-stock th, .ab-pl .is-cost th { padding-inline-start: 1.25rem; }
        .ab-pl tbody tr.is-total > *, .ab-pl tbody tr.is-subtotal > * { border-top: 1px solid #94a3b8; }
        .ab-pl tbody tr.is-net > * { border-top: 2px solid var(--ink); font-weight: 700; font-size: 1.05rem; padding-block: .8rem; }
        .ab-pl thead .ab-pl-from { width: 30%; text-align: start; } .ab-pl-walk div { position: relative; height: 14px; }
        .ab-pl-walk span { position: absolute; inset-block: 0; min-width: 2px; border-radius: 3px; background: #334155; }
        .ab-pl-walk .sales { background: var(--sales); } .ab-pl-walk .stock { background: var(--stock); } .ab-pl-walk .cost { background: var(--cost); }
        .ab-pl-walk .net { background: var(--good); } .ab-pl-walk .net.is-loss { background: var(--bad); }
        .ab-pl-months button { padding: .15rem .5rem; margin-inline-start: -.5rem; border-radius: .4rem; font-weight: 500; color: var(--ink); cursor: pointer; }
        .ab-pl-months button:hover, .ab-pl .ab-pl-months button:focus-visible { outline: none; background: #e2e8f0; }
        .ab-pl-months tr.is-now > * { background: #f8fafc; font-weight: 600; }
        .ab-pl-trend .fi-wi-chart-canvas-ctn { position: relative; height: 280px; }
        .ab-pl-dim { opacity: .5; transition: opacity .15s; }
        @media (max-width: 1150px) { .ab-pl-top { grid-template-columns: minmax(0, 1fr); } }
        @media (max-width: 800px) { .ab-pl .wide { display: none; } }
        @media (max-width: 640px) {
            .ab-pl-card { padding: 1rem; } .ab-pl-tiles { grid-template-columns: minmax(0, 1fr); padding: 0; } .ab-pl-tiles > div { padding: .9rem 1rem; }
            .ab-pl-tiles > div + div { border-inline-start: 0; border-top: 1px solid var(--rule); }
            .ab-pl-end { margin-inline-start: 0; } .ab-pl table { font-size: .875rem; } .ab-pl .narrow { display: none; }
        }
    </style>

    <div class="ab-pl">
        <div class="ab-pl-bar">
            <div class="ab-pl-modes" role="group" aria-label="Period">
                @foreach (['month' => 'Month', 'year' => 'Year', 'dates' => 'Dates'] as $key => $name)
                    <button type="button" wire:click="$set('mode', '{{ $key }}')" aria-pressed="{{ $mode === $key ? 'true' : 'false' }}">{{ $name }}</button>
                @endforeach
            </div>
            @if ($mode === 'dates')
                <div class="ab-pl-step">
                    <x-filament::input.wrapper><x-filament::input type="date" wire:model.live.debounce.600ms="from" aria-label="From" /></x-filament::input.wrapper>
                    <span>to</span>
                    <x-filament::input.wrapper><x-filament::input type="date" wire:model.live.debounce.600ms="to" aria-label="To" /></x-filament::input.wrapper>
                </div>
            @else
                <div class="ab-pl-step">
                    <x-filament::icon-button icon="heroicon-m-chevron-left" color="gray" wire:click="step(-1)" :label="'Previous '.$mode" />
                    <x-filament::input.wrapper>
                        @if ($mode === 'year')
                            <x-filament::input.select wire:model.live="year" wire:key="year" aria-label="Year">
                                @foreach ($years as $y)<option value="{{ $y }}">{{ $y }}</option>@endforeach
                            </x-filament::input.select>
                        @else
                            <x-filament::input.select wire:model.live="month" wire:key="month" aria-label="Month">
                                @foreach ($months as $value => $name)<option value="{{ $value }}">{{ $name }}</option>@endforeach
                            </x-filament::input.select>
                        @endif
                    </x-filament::input.wrapper>
                    <x-filament::icon-button icon="heroicon-m-chevron-right" color="gray" wire:click="step(1)" :label="'Next '.$mode" :disabled="$latest" />
                </div>
            @endif
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="branch" aria-label="Branch">
                    <option value="">All branches</option>
                    @foreach ($branches as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <span wire:loading.delay class="note" role="status">Asking Sales and Inventory…</span>
            <div class="ab-pl-end">
                <x-filament::button wire:click="tryAgain" wire:loading.attr="disabled" icon="heroicon-m-arrow-path" color="gray">Refresh</x-filament::button>
                <x-filament::button tag="a" :href="$printUrl" target="_blank" icon="heroicon-m-printer" color="gray">Print</x-filament::button>
            </div>
        </div>

        @if ($pl['missing'])
            <div class="ab-pl-alert" role="alert">
                <strong>Data can't be fetched from {{ collect($pl['missing'])->keys()->map(fn ($s) => \App\Support\Systems::label($s))->join(' and ') }}</strong>
                <p>Net profit is not shown, because a figure is missing. Check that the other computer is on and connected, then try again.</p>
                <details class="note" style="margin:.35rem 0 .75rem">
                    <summary style="cursor:pointer">Technical details</summary>
                    @foreach ($pl['missing'] as $message)<p style="overflow-wrap:anywhere">{{ $message }}</p>@endforeach
                </details>
                <x-filament::button wire:click="tryAgain" wire:loading.attr="disabled" icon="heroicon-m-arrow-path" size="sm">Try again</x-filament::button>
            </div>
        @endif

        <div class="ab-pl-top" wire:loading.delay.class="ab-pl-dim">
            <section class="ab-pl-card ab-pl-net {{ $net === null ? 'is-unknown' : ($loss ? 'is-loss' : '') }}">
                <h2>{{ $loss ? 'Net loss' : 'Net profit' }} · {{ $label }}</h2>
                @if ($net === null)
                    <p>Not shown until every figure arrives</p>
                @else
                    <p class="big num {{ $loss ? 'bad' : '' }}">{{ $rm($net) }}</p>
                    @if ($per100 !== null)
                        <p>{{ $loss ? 'Lost' : 'Kept' }} RM {{ number_format($per100, 2) }} {{ $loss ? 'on' : 'of' }} every RM 100 sold.</p>
                    @endif
                    @if ($change = $against($net, $before['net_profit'], percent: false))
                        <small class="{{ $change['tone'] }}">{{ $change['arrow'] }} {{ $change['text'] }}</small>
                    @endif
                @endif
            </section>
            <section class="ab-pl-card ab-pl-tiles" aria-label="Main figures">
                @foreach ($tiles as [$name, $value, $kind, $source, $change, $extra])
                    <div>
                        <h3><i class="dot {{ $kind }}"></i>{{ $name }}</h3>
                        <p class="value num">{{ $value === null ? '—' : $rm($value) }}</p>
                        @if ($extra)<small>{{ $extra }}</small>@endif
                        @if ($change)<small class="{{ $change['tone'] }}">{{ $change['arrow'] }} {{ $change['text'] }}</small>@endif
                        @if ($kind === 'cost' && $waiting['count'])
                            <a class="ab-pl-wait" href="{{ $expensesUrl }}" wire:navigate title="Open expenses">{{ $rm($waiting['total']) }} more is waiting for approval</a>
                        @endif
                    </div>
                @endforeach
            </section>
        </div>

        <section class="ab-pl-card" wire:loading.delay.class="ab-pl-dim">
            <div class="ab-pl-title">
                <h2>{{ $label }} · {{ $branchId ? $branches[$branchId] : 'All branches' }}</h2>
                <span class="note">Read live, {{ $time }}</span>
            </div>
            <table>
                <thead>
                    <tr>
                        <th scope="col">Item</th>
                        <th scope="col" class="wide ab-pl-from">From sales to profit</th>
                        <th scope="col">Amount (RM)</th>
                        <th scope="col">% of sales</th>
                        <th scope="col" class="wide">{{ $beforeLabel }} (RM)</th>
                        <th scope="col" class="wide">Change (RM)</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php $diff = $row['now'] === null || $row['then'] === null ? null : round($row['now'] - $row['then'], 2); @endphp
                        <tr class="is-{{ $row['kind'] }}">
                            <th scope="row">{{ $row['kind'] === 'net' && $loss ? 'Net loss' : $row['name'] }}</th>
                            <td class="wide ab-pl-walk" aria-hidden="true">
                                @if ($row['bar'])
                                    <div><span class="{{ $row['kind'] }} {{ $row['kind'] === 'net' && $loss ? 'is-loss' : '' }}" style="inset-inline-start:min({{ $row['bar'][0] }}%, calc(100% - 2px));width:{{ $row['bar'][1] }}%"></span></div>
                                @endif
                            </td>
                            <td class="num {{ $row['kind'] === 'net' && $loss ? 'bad' : '' }}">
                                @if ($row['now'] !== null) {{ $money($row['now']) }}
                                @elseif ($row['source']) <span class="bad">No answer from {{ $row['source'] }}</span>
                                @else — @endif
                            </td>
                            <td class="num">{{ $row['share'] === null ? '—' : ($row['share'] < 0 ? '−' : '').number_format(abs($row['share']), 1).'%' }}</td>
                            <td class="num wide">{{ $row['then'] === null ? '—' : $money($row['then']) }}</td>
                            {{-- Costs are negative, so a plus is always good for profit and a minus always bad. --}}
                            <td class="num wide {{ $diff > 0 ? 'good' : ($diff < 0 ? 'bad' : '') }}">{{ $diff === null ? '—' : ($diff > 0 ? '+' : '').$money($diff) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <p class="note" style="margin-top:.9rem">Batteries count as a cost when they are sold, not when they are bought, so supplier bills are not in this report. Only approved running costs are counted.</p>
        </section>

        <div class="ab-pl-trend" wire:loading.delay.class="ab-pl-dim">
            @livewire(\App\Systems\Accounting\Filament\Widgets\ProfitTrend::class, ['trend' => $trend], key('profit-trend-'.md5(json_encode($trend))))
        </div>

        <section class="ab-pl-card ab-pl-trend ab-pl-months" wire:loading.delay.class="ab-pl-dim">
            <div class="ab-pl-title"><h2>Month by month</h2><span class="note">Click a month to open it</span></div>
            <table>
                <thead><tr><th scope="col">Month</th><th scope="col">Sales (RM)</th><th scope="col" class="narrow">Cost of batteries (RM)</th><th scope="col" class="narrow">Running costs (RM)</th><th scope="col">Net profit (RM)</th></tr></thead>
                <tbody>
                    @foreach (array_reverse($trend['keys'], true) as $i => $key)
                        @php [$s, $c, $r, $n] = array_column($trend['series'], $i); @endphp
                        <tr class="{{ $mode === 'month' && $key === $month ? 'is-now' : '' }}">
                            <th scope="row"><button type="button" wire:click="openMonth('{{ $key }}')">{{ $trend['labels'][$i] }}</button></th>
                            <td class="num">{{ $s === null ? '—' : $money($s) }}</td>
                            <td class="num narrow">{{ $c === null ? '—' : $money($c) }}</td>
                            <td class="num narrow">{{ $money($r) }}</td>
                            <td class="num {{ $n < 0 ? 'bad' : '' }}">{{ $n === null ? '—' : $money($n) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    </div>
</x-filament-panels::page>
