{{-- Every error page: what happened, what to do, and the way back to the system the person was in. Nothing here needs the database. --}}
@php
    $at = in_array(request()->segment(1), \App\Support\Systems::ALL, true) ? request()->segment(1) : null;
    $colour = $at ? \App\Support\Systems::colour($at) : '#334155';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · AutoBattery</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 0; background: #f4f4f5; color: #18181b; }
        main { max-width: 560px; margin: 14vh auto 0; background: #fff; border-radius: 12px; border-top: 8px solid {{ $colour }}; padding: 32px; box-shadow: 0 1px 2px rgba(0,0,0,.06); }
        .from { color: #52525b; font-size: .95rem; margin: 0 0 12px; }
        h1 { font-size: 1.6rem; margin: 0 0 8px; }
        p { line-height: 1.5; margin: 0 0 20px; }
        a { display: inline-block; padding: 10px 18px; border-radius: 8px; border: 1px solid #18181b; color: #18181b; text-decoration: none; font-weight: 600; margin: 0 8px 8px 0; }
        a.main { background: #18181b; color: #fff; }
        small { color: #52525b; }
    </style>
</head>
<body>
<main>
    <p class="from">AutoBattery{{ $at ? ' · '.\App\Support\Systems::label($at) : '' }}</p>
    <h1>{{ $title }}</h1>
    <p>{{ $text }}</p>
    @if ($retry ?? false)
        <a class="main" href="{{ request()->isMethod('get') ? request()->fullUrl() : url('/'.$at) }}">Try again</a>
    @endif
    <a @class(['main' => ! ($retry ?? false)]) href="{{ url('/'.$at) }}">{{ $at ? 'Back to '.\App\Support\Systems::label($at) : 'Back to the start page' }}</a>
    <div><small>Code {{ $code }} · {{ now()->format('j M Y, H:i') }}</small></div>
</main>
</body>
</html>
