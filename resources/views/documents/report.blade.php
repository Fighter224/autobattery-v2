{{-- A system's report on paper (App\Support\SystemReport). --}}
@include('documents.style')
<div class="ab-doc">
    <div class="ab-top">
        <div class="ab-brand">
            <div class="ab-logo">@include('filament.logo')</div>
            <div>
                <div class="ab-company">AutoBattery</div>
                <div>{{ \App\Support\Systems::label($system) }} department</div>
            </div>
        </div>
        <div class="ab-title">
            <h1>{{ $title }}</h1>
            <div>{{ $chosen }}</div>
        </div>
    </div>
    <p style="margin:16px 0">{{ $about }}</p>
    <table class="ab-lines">
        <thead><tr>@foreach ($headings as $heading)<th @class(['ab-r' => $heading['number']])>{{ $heading['name'] }}</th>@endforeach</tr></thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>@foreach ($row as $key => $value)<td @class(['ab-r' => $headings[$key]['number']])>{{ $value }}</td>@endforeach</tr>
            @empty
                <tr><td colspan="{{ count($headings) }}">Nothing in this period.</td></tr>
            @endforelse
            @if ($totals)
                <tr class="ab-strong">@foreach ($totals as $value)<td @class(['ab-r' => ! $loop->first])>{{ $loop->first ? 'Total' : $value }}</td>@endforeach</tr>
            @endif
        </tbody>
    </table>
    <div class="ab-foot">AutoBattery · {{ $title }} · Printed {{ $time }}</div>
</div>
