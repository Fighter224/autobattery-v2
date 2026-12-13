@if ($list === [])
    <p style="padding:16px 0;text-align:center">{{ $empty }}</p>
@else
    <div style="overflow-x:auto">
        <table style="width:100%;font-size:.9rem;border-collapse:collapse">
            <thead><tr style="text-align:left;color:#52525b">
                @foreach (['Made', 'Type', 'Made by', 'Size', ''] as $h)<th scope="col" style="{{ $cell }}">{{ $h }}</th>@endforeach
            </tr></thead>
            <tbody>
                @foreach ($list as $b)
                    <tr style="{{ $line }}" wire:key="{{ ($fromHere ? 'here-' : 'hq-').$b['id'] }}">
                        <td style="{{ $cell }};white-space:nowrap">{{ $when($b) }}</td>
                        <td style="{{ $cell }}">{{ ucfirst($b['kind']) }}</td>
                        <td style="{{ $cell }}">{{ $b['by'] }}</td>
                        <td style="{{ $cell }};white-space:nowrap">{{ $size($b) }}</td>
                        <td style="{{ $cell }};text-align:right;white-space:nowrap">{{ ($this->downloadAction)(['id' => $b['id'], 'here' => $fromHere]) }} {{ ($this->restoreAction)(['id' => $b['id'], 'here' => $fromHere, 'when' => $when($b)]) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
