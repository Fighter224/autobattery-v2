<x-filament-widgets::widget>
    <x-filament::section icon="heroicon-o-arrows-right-left" heading="Links to the other systems"
        description="Lists copied from other systems, and events waiting to be sent. Sync runs every minute; use Sync now to run it straight away.">
        <x-slot name="afterHeader">
            <x-filament::button wire:click="syncNow" wire:loading.attr="disabled" icon="heroicon-m-arrow-path" size="sm">Sync now</x-filament::button>
        </x-slot>
        <table style="width:100%;font-size:.9rem;border-collapse:collapse">
            <thead>
                <tr style="text-align:left;color:#71717a">
                    <th style="padding:6px 8px">From</th><th style="padding:6px 8px">List</th><th style="padding:6px 8px">Records</th>
                    <th style="padding:6px 8px">Last updated</th><th style="padding:6px 8px">Problem</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($feeds as $f)
                    <tr style="border-top:1px solid rgba(127,127,127,.2)">
                        <td style="padding:6px 8px">{{ $f['source'] }}</td>
                        <td style="padding:6px 8px">{{ str_replace('_', ' ', $f['feed']) }}</td>
                        <td style="padding:6px 8px">{{ $f['count'] }}</td>
                        <td style="padding:6px 8px">{{ $f['last_success'] ?? 'never' }}</td>
                        <td style="padding:6px 8px;color:#e11d48">{{ $f['error'] }}</td>
                    </tr>
                @endforeach
                @if ($received !== null)
                    <tr style="border-top:1px solid rgba(127,127,127,.2)">
                        <td style="padding:6px 8px">Procurement</td><td style="padding:6px 8px">goods received (sent to us)</td>
                        <td style="padding:6px 8px">{{ $received }}</td><td></td><td></td>
                    </tr>
                @endif
            </tbody>
        </table>
        <p style="margin-top:12px;font-size:.9rem">
            Events waiting to be sent: <strong>{{ $waiting }}</strong>
            @if ($lastError) <span style="color:#e11d48"> · last problem: {{ $lastError }}</span> @endif
        </p>
    </x-filament::section>
</x-filament-widgets::widget>
