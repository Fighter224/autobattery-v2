<x-filament-panels::page>
    <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center">
        <x-filament::input.wrapper>
            <x-filament::input.select wire:model.live="table" aria-label="Table">
                @foreach ($tables as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>
        <x-filament::input.wrapper>
            <x-filament::input type="search" wire:model.live.debounce.500ms="search" placeholder="Search" aria-label="Search" />
        </x-filament::input.wrapper>
        <x-filament::button wire:click="$refresh" wire:loading.attr="disabled" icon="heroicon-m-arrow-path" color="gray">Refresh</x-filament::button>
        <span wire:loading style="font-size:.9rem;color:#52525b">Asking {{ $owner }}…</span>
    </div>

    @if ($error)
        <x-filament::section>
            <div role="alert" style="text-align:center;padding:32px 16px">
                <strong style="font-size:1.15rem;color:#9f1239">Data can't be fetched</strong>
                <p style="margin:8px 0 4px">{{ $owner }} did not answer. Check that its computer is on and connected, then try again.</p>
                <p style="margin:0 0 16px;font-size:.85rem;color:#52525b;overflow-wrap:anywhere">{{ $error }}</p>
                <x-filament::button wire:click="$refresh" wire:loading.attr="disabled" icon="heroicon-m-arrow-path">Try again</x-filament::button>
            </div>
        </x-filament::section>
    @else
        <x-filament::section>
            <p style="font-size:.9rem;color:#52525b;margin:0 0 12px">
                {{ number_format($data['total']) }} {{ $data['total'] === 1 ? 'record' : 'records' }} from {{ $owner }} ({{ $from }}), fetched at {{ $time }}
            </p>
            <div style="overflow-x:auto">
                <table style="width:100%;font-size:.9rem;border-collapse:collapse">
                    <thead>
                        <tr style="text-align:left;color:#52525b">
                            @foreach ($data['columns'] as $column)
                                <th scope="col" style="padding:8px;white-space:nowrap">{{ $column }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($data['rows'] as $row)
                            <tr style="border-top:1px solid rgba(127,127,127,.2)">
                                @foreach ($row as $value)
                                    <td style="padding:8px">{{ $value ?? '—' }}</td>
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
    @endif
</x-filament-panels::page>
