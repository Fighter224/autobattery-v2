@php($systems = array_filter(\App\Support\Systems::ALL, fn ($s) => $s !== $current && \App\Support\Systems::url($s)))
@if ($systems)
    <x-filament::dropdown placement="bottom-end" teleport>
        <x-slot name="trigger">
            <x-filament::button color="gray" size="sm" icon="heroicon-m-squares-2x2" outlined>Systems</x-filament::button>
        </x-slot>
        <x-filament::dropdown.list>
            @foreach ($systems as $s)
                <x-filament::dropdown.list.item :href="\App\Support\Systems::url($s)" tag="a">
                    <span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:{{ \App\Support\Systems::colour($s) }};margin-right:6px"></span>
                    {{ \App\Support\Systems::label($s) }}
                </x-filament::dropdown.list.item>
            @endforeach
        </x-filament::dropdown.list>
    </x-filament::dropdown>
@endif
