<x-filament-widgets::widget>
    <x-filament::section icon="heroicon-o-arrows-right-left" heading="Links to the other systems"
        description="Lists that belong to another system are read from it each time. Nothing is copied here.">
        <x-slot name="afterHeader">
            <x-filament::button wire:click="syncNow" wire:loading.attr="disabled" icon="heroicon-m-arrow-path" size="sm">Check again</x-filament::button>
        </x-slot>
        <table style="width:100%;font-size:.9rem;border-collapse:collapse">
            <thead>
                <tr style="text-align:left;color:#71717a">
                    <th style="padding:6px 8px">From</th><th style="padding:6px 8px">List</th><th style="padding:6px 8px">Records</th><th style="padding:6px 8px">Now</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lists as $l)
                    <tr style="border-top:1px solid rgba(127,127,127,.2)">
                        <td style="padding:6px 8px">{{ $l['source'] }}</td>
                        <td style="padding:6px 8px">{{ $l['list'] }}</td>
                        <td style="padding:6px 8px">{{ $l['count'] ?? '—' }}</td>
                        <td style="padding:6px 8px"><x-filament::badge style="width:fit-content" :color="$l['count'] === null ? 'danger' : 'success'">{{ $l['count'] === null ? 'Offline' : 'Online' }}</x-filament::badge></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p style="margin-top:12px;font-size:.9rem">
            Messages waiting to be sent: <strong>{{ $waiting }}</strong>
            @if ($lastError) <span style="color:#e11d48"> · last problem: {{ $lastError }}</span> @endif
        </p>
    </x-filament::section>
</x-filament-widgets::widget>
