<x-filament-widgets::widget>
    <x-filament::section icon="heroicon-o-building-office" heading="All systems"
        description="Live figures, asked from each system now through the data link.">
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px">
            @foreach ($systems as $s)
                <div style="border-radius:12px;border:1px solid rgba(127,127,127,.25);border-top:6px solid {{ $s['colour'] }};padding:14px 16px">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
                        <strong style="font-size:1.05rem">{{ $s['label'] }}</strong>
                        <span style="font-size:.8rem;padding:2px 8px;border-radius:999px;background:{{ $s['online'] ? '#dcfce7' : '#ffe4e6' }};color:{{ $s['online'] ? '#166534' : '#9f1239' }}">
                            {{ $s['online'] ? 'online' : 'offline' }}
                        </span>
                    </div>
                    @if ($s['online'])
                        @foreach ($s['metrics'] as $m)
                            <div style="display:flex;justify-content:space-between;font-size:.92rem;padding:3px 0">
                                <span style="color:#71717a">{{ $m['label'] }}</span><strong>{{ $m['text'] }}</strong>
                            </div>
                        @endforeach
                        @if ($s['waiting'])
                            <div style="font-size:.85rem;color:#b45309;margin-top:6px">{{ $s['waiting'] }} event(s) waiting to be sent</div>
                        @endif
                    @else
                        <div style="font-size:.85rem;color:#9f1239">{{ $s['error'] }}</div>
                    @endif
                </div>
            @endforeach
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
