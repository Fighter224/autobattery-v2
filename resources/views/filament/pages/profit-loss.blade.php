@php
    $rm = fn ($v) => ($v < 0 ? '−' : '').'RM '.number_format(abs((float) $v), 2);
    $cell = 'padding:10px 8px';
    $sub = 'padding:10px 8px 10px 28px;color:#3f3f46';
@endphp
<x-filament-panels::page>
    <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center">
        <x-filament::input.wrapper>
            <x-filament::input.select wire:model.live="mode" aria-label="Period">
                <option value="month">One month</option>
                <option value="dates">From – to dates</option>
            </x-filament::input.select>
        </x-filament::input.wrapper>
        @if ($mode === 'dates')
            <x-filament::input.wrapper>
                <x-filament::input type="date" wire:model.live.debounce.600ms="from" aria-label="From" />
            </x-filament::input.wrapper>
            <span>to</span>
            <x-filament::input.wrapper>
                <x-filament::input type="date" wire:model.live.debounce.600ms="to" aria-label="To" />
            </x-filament::input.wrapper>
        @else
            <x-filament::input.wrapper>
                <x-filament::input type="month" wire:model.live.debounce.600ms="month" aria-label="Month" />
            </x-filament::input.wrapper>
        @endif
        <x-filament::input.wrapper>
            <x-filament::input.select wire:model.live="branch" aria-label="Branch">
                <option value="">All branches</option>
                @foreach ($branches as $id => $name)
                    <option value="{{ $id }}">{{ $name }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>
        <x-filament::button wire:click="tryAgain" wire:loading.attr="disabled" icon="heroicon-m-arrow-path" color="gray">Refresh</x-filament::button>
        <span wire:loading style="font-size:.9rem;color:#52525b">Asking Sales and Inventory…</span>
    </div>

    <x-filament::section>
        <x-slot name="heading">{{ $label }}{{ $branchId ? ' · '.$branches[$branchId] : ' · All branches' }}</x-slot>
        <x-slot name="description">Fetched at {{ $time }}</x-slot>

        @if ($pl['missing'])
            <div role="alert" style="border:1px solid #fecdd3;background:#fff1f2;border-radius:8px;padding:12px 16px;margin-bottom:16px">
                <strong style="color:#9f1239">Data can't be fetched</strong>
                <p style="margin:4px 0 8px">Some figures did not arrive, so net profit is not shown. Check that the other computer is on and connected, then try again.</p>
                @foreach ($pl['missing'] as $message)
                    <p style="margin:0 0 4px;font-size:.85rem;color:#52525b;overflow-wrap:anywhere">{{ $message }}</p>
                @endforeach
                <x-filament::button wire:click="tryAgain" wire:loading.attr="disabled" icon="heroicon-m-arrow-path" size="sm" style="margin-top:8px">Try again</x-filament::button>
            </div>
        @endif

        @php
            $line = function ($value, ?string $from = null) use ($rm) {
                return $value === null
                    ? '<span style="color:#9f1239;font-weight:600">Data can\'t be fetched'.($from ? ' ('.e($from).')' : '').'</span>'
                    : e($rm($value));
            };
        @endphp
        <table style="width:100%;max-width:760px;font-size:.95rem;border-collapse:collapse">
            <tbody>
                <tr>
                    <th scope="row" style="{{ $cell }};text-align:left">Sales revenue</th>
                    <td style="{{ $cell }};text-align:right">{!! $line($pl['revenue'], 'Sales') !!}</td>
                </tr>
                <tr>
                    <th scope="row" style="{{ $sub }};text-align:left;font-weight:400">Less: cost of batteries sold</th>
                    <td style="{{ $cell }};text-align:right">{!! $line($pl['cost_of_sales'] === null ? null : -$pl['cost_of_sales'], 'Inventory') !!}</td>
                </tr>
                <tr style="border-top:1px solid rgba(127,127,127,.35)">
                    <th scope="row" style="{{ $cell }};text-align:left">Gross profit
                        @if ($pl['gross_margin'] !== null)
                            <span style="font-weight:400;color:#52525b">({{ number_format($pl['gross_margin'], 1) }}% of sales)</span>
                        @endif
                    </th>
                    <td style="{{ $cell }};text-align:right;font-weight:600">{!! $pl['gross_profit'] === null ? '<span style="color:#52525b">—</span>' : e($rm($pl['gross_profit'])) !!}</td>
                </tr>
                <tr>
                    <th scope="row" colspan="2" style="{{ $cell }};text-align:left;padding-top:18px">Running costs (approved)</th>
                </tr>
                @forelse ($pl['expenses'] as $category => $amount)
                    <tr>
                        <th scope="row" style="{{ $sub }};text-align:left;font-weight:400">{{ $category }}</th>
                        <td style="{{ $cell }};text-align:right">{{ $rm(-$amount) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="2" style="{{ $sub }}">No approved running costs in this period.</td></tr>
                @endforelse
                <tr>
                    <th scope="row" style="{{ $sub }};text-align:left">Total running costs</th>
                    <td style="{{ $cell }};text-align:right">{{ $rm(-$pl['running_costs']) }}</td>
                </tr>
                <tr style="border-top:2px solid rgba(127,127,127,.6)">
                    <th scope="row" style="{{ $cell }};text-align:left;font-size:1.05rem">Net profit</th>
                    <td style="{{ $cell }};text-align:right;font-size:1.05rem;font-weight:700;color:{{ ($pl['net_profit'] ?? 0) < 0 ? '#9f1239' : 'inherit' }}">
                        @if ($pl['net_profit'] === null)
                            <span style="color:#52525b;font-weight:400">Not shown until every figure arrives</span>
                        @else
                            {{ $rm($pl['net_profit']) }}
                        @endif
                    </td>
                </tr>
            </tbody>
        </table>
    </x-filament::section>

    @livewire(\App\Systems\Accounting\Filament\Widgets\ProfitTrend::class, ['branch' => $branchId], key('profit-trend-'.($branchId ?? 'all').'-'.$tries))
</x-filament-panels::page>
