{{-- One battery's suppliers, cheapest first, each with its own cost and Change button. --}}
@php
    $battery = $getRecord();
    $usable = fn ($p) => $p->active && $p->supplier->active && (float) $p->unit_cost > 0;
    $prices = $battery->prices->sortBy(fn ($p) => [$usable($p) ? 0 : 1, (float) $p->unit_cost])->values();
    $current = $prices->filter($usable);
    $cheapest = $current->count() > 1 && (float) $current->first()->unit_cost < (float) $current->last()->unit_cost ? (float) $current->first()->unit_cost : null;
@endphp
<div class="ab-costs">
    @if ($current->isEmpty())
        <div><x-filament::badge color="warning">Needs cost</x-filament::badge></div>
    @endif
    @foreach ($prices as $p)
        <div class="ab-cost" wire:key="cost-{{ $p->id }}">
            <span class="ab-cost-name">{{ $p->supplier->name }}
                @if (! $p->supplier->active || ! $p->active)
                    <small>{{ $p->supplier->active ? 'cannot be ordered' : 'inactive supplier' }}</small>
                @elseif ($cheapest !== null && (float) $p->unit_cost === $cheapest)
                    <small class="ab-cost-best">cheapest</small>
                @endif
            </span>
            <strong>{{ \App\Support\Numbers::money($p->unit_cost) }}</strong>
            @if (\App\Support\Staff::isManager())
                <x-filament::link tag="button" size="sm" :aria-label="'Change the cost from '.$p->supplier->name"
                    wire:click="mountAction('cost', { price: '{{ $p->id }}' }, { table: true, recordKey: '{{ $battery->id }}' })">Change</x-filament::link>
            @endif
        </div>
    @endforeach
</div>
