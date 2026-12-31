<div style="display:flex;align-items:center;gap:.6rem">
    <span style="display:inline-flex;align-items:center;justify-content:center;width:2.1rem;height:2.1rem;border-radius:.55rem;background:{{ \App\Support\Systems::colour($system) }};color:#fff">
        <span style="display:block;width:1.25rem;height:1.25rem">@include('filament.logo')</span>
    </span>
    <span style="line-height:1.1">
        <span style="display:block;font-weight:700;font-size:1.05rem;color:#0f172a">AutoBattery</span>
        <span style="display:block;font-size:.78rem;font-weight:600;letter-spacing:.04em;text-transform:uppercase;color:{{ \App\Support\Systems::colour($system) }}">{{ \App\Support\Systems::label($system) }}</span>
    </span>
</div>
