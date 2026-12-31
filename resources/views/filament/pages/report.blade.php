{{-- One system's report (App\Support\SystemReport). --}}
<x-filament-panels::page>
    <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center">
        @if (\App\Support\SystemReport::has($system, 'dates'))
            <label style="display:flex;gap:8px;align-items:center;font-size:.9rem">From
                <x-filament::input.wrapper><x-filament::input type="date" wire:model.live.debounce.600ms="from" /></x-filament::input.wrapper>
            </label>
            <label style="display:flex;gap:8px;align-items:center;font-size:.9rem">To
                <x-filament::input.wrapper><x-filament::input type="date" wire:model.live.debounce.600ms="to" /></x-filament::input.wrapper>
            </label>
        @endif
        @if (count($locations) > 1)
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="location" aria-label="Location">
                    <option value="">All locations</option>
                    @foreach ($locations as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        @endif
        @if (\App\Support\SystemReport::has($system, 'type'))
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="type" aria-label="Type of location">
                    <option value="">All types of location</option>
                    @foreach ($types as $key => $name)
                        <option value="{{ $key }}">{{ $name }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        @endif
        <x-filament::button tag="a" :href="$printUrl" target="_blank" icon="heroicon-m-printer" color="gray" style="margin-left:auto">Print</x-filament::button>
    </div>

    <x-filament::section>
        <p style="font-size:.9rem;color:#52525b;margin:0 0 12px">{{ $about }} {{ $chosen }}.</p>
        <div style="overflow-x:auto">
            <table style="width:100%;font-size:.9rem;border-collapse:collapse;font-variant-numeric:tabular-nums">
                <thead>
                    <tr style="color:#52525b">
                        @foreach ($headings as $heading)
                            <th scope="col" style="padding:8px;white-space:nowrap;text-align:{{ $heading['number'] ? 'right' : 'left' }}">{{ $heading['name'] }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr style="border-top:1px solid rgba(127,127,127,.2)">
                            @foreach ($row as $key => $value)
                                <td style="padding:8px;text-align:{{ $headings[$key]['number'] ? 'right' : 'left' }}">{{ $value }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="{{ count($headings) }}" style="padding:24px 8px;text-align:center">Nothing in this period.</td></tr>
                    @endforelse
                </tbody>
                @if ($totals)
                    <tfoot>
                        <tr style="border-top:2px solid rgba(127,127,127,.5);font-weight:700">
                            @foreach ($totals as $value)
                                <td style="padding:8px;text-align:{{ $loop->first ? 'left' : 'right' }}">{{ $loop->first ? 'Total' : $value }}</td>
                            @endforeach
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
