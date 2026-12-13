@php
    $when = fn (array $b) => \Illuminate\Support\Carbon::parse($b['made_at'])->format('d M Y, H:i:s');
    $size = fn (array $b) => number_format($b['size'] / 1024).' KB';
    $cell = 'padding:8px';
    $line = 'border-top:1px solid rgba(127,127,127,.2)';
@endphp
<x-filament-panels::page>
    <x-filament::section heading="Backups at HQ">
        @if ($error)
            <div role="alert" style="text-align:center;padding:24px 16px">
                <strong style="font-size:1.15rem;color:#9f1239">HQ can't be reached</strong>
                <p style="margin:8px 0 4px">The list of backups is kept at HQ. You can still restore a copy from this computer, below.</p>
                <p style="margin:0 0 16px;font-size:.85rem;color:#52525b;overflow-wrap:anywhere">{{ $error }}</p>
                <x-filament::button wire:click="$refresh" icon="heroicon-m-arrow-path">Try again</x-filament::button>
            </div>
        @else
            @include('filament.pages.backup-list', ['list' => $backups, 'fromHere' => false, 'empty' => 'No backups yet. Press Back up now to make the first one.'])
        @endif
    </x-filament::section>

    <x-filament::section heading="Copies on this computer"
        description="Your recent backups, and your data as it was before each restore. Choose a “before restore” copy to undo a restore.">
        @include('filament.pages.backup-list', ['list' => $here, 'fromHere' => true, 'empty' => 'No copies yet.'])
    </x-filament::section>

    @if ($others)
        <x-filament::section heading="Other systems" description="Kept here for them. Each system restores its own data, from its own Backup & recovery page.">
            <div style="overflow-x:auto">
                <table style="width:100%;font-size:.9rem;border-collapse:collapse">
                    <thead><tr style="text-align:left;color:#52525b">
                        @foreach (['System', 'Backups', 'Last backup', 'Size', 'Made by'] as $h)<th scope="col" style="{{ $cell }}">{{ $h }}</th>@endforeach
                    </tr></thead>
                    <tbody>
                        @foreach ($others as $name => $list)
                            <tr style="{{ $line }}">
                                <td style="{{ $cell }}">{{ \App\Support\Systems::label($name) }}</td>
                                <td style="{{ $cell }}">{{ count($list) }}</td>
                                <td style="{{ $cell }}">{{ $list ? $when($list[0]) : 'Never' }}</td>
                                <td style="{{ $cell }}">{{ $list ? $size($list[0]) : '—' }}</td>
                                <td style="{{ $cell }}">{{ $list[0]['by'] ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
