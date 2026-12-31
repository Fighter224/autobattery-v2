@php
    $rm = fn ($v) => 'RM '.number_format((float) $v, 2);
@endphp
<x-filament-panels::page>
    @if ($error)
        <x-filament::section>
            <div role="alert" style="text-align:center;padding:32px 16px">
                <strong style="font-size:1.15rem;color:#9f1239">Data can't be fetched</strong>
                <p style="margin:8px 0 4px">Sales did not answer. Check that its computer is on and connected, then try again.</p>
                <p style="margin:0 0 16px;font-size:.85rem;color:#52525b;overflow-wrap:anywhere">{{ $error }}</p>
                <x-filament::button wire:click="$refresh" wire:loading.attr="disabled" icon="heroicon-m-arrow-path">Try again</x-filament::button>
            </div>
        </x-filament::section>
    @else
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px">
            @foreach (['issued' => 'Issued (still owed)', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $key => $title)
                @php($t = $totals[$key] ?? ['count' => 0, 'total' => 0, 'paid' => 0, 'owed' => 0])
                <x-filament::section compact>
                    <div style="font-size:.85rem;color:#52525b">{{ $title }} · {{ number_format($t['count']) }} {{ $t['count'] === 1 ? 'invoice' : 'invoices' }}</div>
                    <div style="font-size:1.35rem;font-weight:700;margin-top:2px">{{ $rm($key === 'issued' ? $t['owed'] : $t['total']) }}</div>
                    <div style="font-size:.8rem;color:#52525b">
                        @if ($key === 'issued')
                            still to pay, of {{ $rm($t['total']) }}
                        @elseif ($key === 'completed')
                            total
                        @else
                            total, not counted as sales
                        @endif
                    </div>
                </x-filament::section>
            @endforeach
        </div>
    @endif

    <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center">
        <x-filament::tabs label="Invoice status">
            @foreach ($tabs as $key => $label)
                <x-filament::tabs.item :active="$current === $key" wire:click="show('{{ $key }}')"
                    :badge="$error ? null : ($key === 'all' ? array_sum(array_column($totals, 'count')) : ($totals[$key]['count'] ?? 0))" :badge-color="$current === $key ? 'primary' : 'gray'">{{ $label }}</x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>
        <x-filament::input.wrapper>
            <x-filament::input type="search" wire:model.live.debounce.500ms="search" placeholder="Search invoice, status or branch" aria-label="Search" />
        </x-filament::input.wrapper>
        <x-filament::button wire:click="$refresh" wire:loading.attr="disabled" icon="heroicon-m-arrow-path" color="gray">Refresh</x-filament::button>
        <span wire:loading style="font-size:.9rem;color:#52525b">Asking Sales…</span>
    </div>

    @unless ($error)
        <x-filament::section>
            <p style="font-size:.9rem;color:#52525b;margin:0 0 12px">
                {{ number_format($data['total']) }} {{ $data['total'] === 1 ? 'invoice' : 'invoices' }} from Sales ({{ $from }}), fetched at {{ $time }}
            </p>
            <div style="overflow-x:auto">
                <table style="width:100%;font-size:.9rem;border-collapse:collapse">
                    <thead>
                        <tr style="text-align:left;color:#52525b">
                            @foreach ($data['columns'] as $column)
                                <th scope="col" style="padding:8px;white-space:nowrap;{{ str_contains($column, '(RM)') ? 'text-align:right' : '' }}">{{ $column }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($data['rows'] as $row)
                            <tr style="border-top:1px solid rgba(127,127,127,.2)">
                                @foreach ($row as $i => $value)
                                    <td style="padding:8px;{{ str_contains($data['columns'][$i] ?? '', '(RM)') ? 'text-align:right' : '' }}">{{ $value ?? '—' }}</td>
                                @endforeach
                            </tr>
                        @empty
                            <tr><td colspan="{{ count($data['columns']) }}" style="padding:24px 8px;text-align:center">Nothing found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($data['pages'] > 1)
                <div style="display:flex;gap:12px;align-items:center;justify-content:flex-end;margin-top:12px;font-size:.9rem">
                    <x-filament::button size="sm" color="gray" wire:click="goTo({{ $data['page'] - 1 }})" :disabled="$data['page'] <= 1">Previous</x-filament::button>
                    <span>Page {{ $data['page'] }} of {{ $data['pages'] }}</span>
                    <x-filament::button size="sm" color="gray" wire:click="goTo({{ $data['page'] + 1 }})" :disabled="$data['page'] >= $data['pages']">Next</x-filament::button>
                </div>
            @endif
        </x-filament::section>
    @endunless
</x-filament-panels::page>
