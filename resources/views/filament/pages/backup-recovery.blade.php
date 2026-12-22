@php
    $when = fn (array $b) => \Illuminate\Support\Carbon::parse($b['made_at'])->format('d M Y, H:i:s');
    $size = fn (array $b) => number_format($b['size'] / 1024).' KB';
    $mb = fn (int $bytes) => number_format($bytes / 1048576, 1).' MB';
    $cell = 'padding:8px';
    $line = 'border-top:1px solid rgba(127,127,127,.2)';
@endphp
<x-filament-panels::page>
    <x-filament::section heading="Backups at HQ">
        @if ($error)
            <div role="alert" style="text-align:center;padding:24px 16px">
                <strong style="font-size:1.15rem;color:#9f1239">HQ can't be reached</strong>
                <p style="margin:8px 0 4px">The list of backups is kept at HQ. You can still restore a copy from this computer, below, or upload a backup file.</p>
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

    @if ($latest)
        <x-filament::section heading="Backup schedule" description="Each system backs itself up at these times and restores its own data, from its own Backup & recovery page.">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:12px">
                <span style="font-size:.9rem">Space used at HQ: <strong>{{ $mb($totalBytes) }}</strong></span>
                {{ $this->scheduleAction }}
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px">
                @foreach ($latest as $name => $last)
                    <div style="border:1px solid {{ $last['missed'] ? 'rgba(159,18,57,.5)' : 'rgba(127,127,127,.25)' }};border-radius:10px;padding:12px 14px">
                        <div style="display:flex;justify-content:space-between;gap:8px">
                            <strong>{{ \App\Support\Systems::label($name) }}</strong>
                            @if ($last['missed'])
                                <span style="font-size:.8rem;font-weight:600;color:#fff;background:#9f1239;border-radius:6px;padding:1px 8px">Missed</span>
                            @endif
                        </div>
                        <div style="font-size:.85rem;color:#52525b;margin-bottom:6px">{{ $last['plan'] }}</div>
                        <div style="font-size:.9rem">Last: {{ $last['info'] ? $when($last['info']) : 'Never backed up' }}</div>
                        <div style="font-size:.9rem">Next: {{ $last['next'] }}</div>
                        <div style="font-size:.85rem;color:#52525b">{{ $mb($last['bytes']) }} at HQ</div>
                        @if ($last['pictures'] !== null)
                            <div style="font-size:.85rem;color:#52525b">{{ number_format($last['pictures']) }} {{ $last['pictures'] === 1 ? 'picture' : 'pictures' }} of payments and receipts at HQ</div>
                        @endif
                        @if ($last['missed'])
                            <div style="font-size:.85rem;color:#9f1239;margin-top:4px">A backup time passed without a backup. Check that its computer is on and can reach HQ.</div>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-filament::section>

        <x-filament::section heading="All backup files">
            <div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:12px">
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="onlySystem" aria-label="System">
                        <option value="">Every system</option>
                        @foreach ($latest as $name => $last)
                            <option value="{{ $name }}">{{ \App\Support\Systems::label($name) }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
                <x-filament::input.wrapper>
                    <x-filament::input type="date" wire:model.live="onlyDate" aria-label="Date" />
                </x-filament::input.wrapper>
            </div>
            @if ($files === [])
                <p style="padding:16px 0;text-align:center">{{ $onlySystem || $onlyDate ? 'No backup matches this system and date.' : 'No backups yet.' }}</p>
            @else
                <div style="overflow-x:auto">
                    <table style="width:100%;font-size:.9rem;border-collapse:collapse">
                        <thead><tr style="text-align:left;color:#52525b">
                            @foreach (['Date and time', 'System', 'Type', 'Made by', 'Size', ''] as $h)<th scope="col" style="{{ $cell }}">{{ $h }}</th>@endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($files as $b)
                                <tr style="{{ $line }}" wire:key="file-{{ $b['system'].$b['id'] }}">
                                    <td style="{{ $cell }};white-space:nowrap">{{ $when($b) }}</td>
                                    <td style="{{ $cell }}">{{ \App\Support\Systems::label($b['system']) }}</td>
                                    <td style="{{ $cell }}">{{ ucfirst($b['kind']) }}</td>
                                    <td style="{{ $cell }}">{{ $b['by'] }}</td>
                                    <td style="{{ $cell }};white-space:nowrap">{{ $size($b) }}</td>
                                    <td style="{{ $cell }};text-align:right">{{ ($this->downloadAction)(['id' => $b['id'], 'system' => $b['system']]) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
