<div style="display:flex;align-items:center;gap:.6rem">
    <span style="display:inline-flex;align-items:center;justify-content:center;width:2.1rem;height:2.1rem;border-radius:.55rem;background:{{ \App\Support\Systems::colour($system) }};color:#fff">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:1.25rem;height:1.25rem"><rect x="2" y="7" width="18" height="12" rx="2"/><path d="M22 11v4M7 4v3M15 4v3M6 13h4M8 11v4M13 13h3"/></svg>
    </span>
    <span style="line-height:1.1">
        <span style="display:block;font-weight:700;font-size:1.05rem;color:#0f172a">AutoBattery</span>
        <span style="display:block;font-size:.78rem;font-weight:600;letter-spacing:.04em;text-transform:uppercase;color:{{ \App\Support\Systems::colour($system) }}">{{ \App\Support\Systems::label($system) }}</span>
    </span>
</div>
