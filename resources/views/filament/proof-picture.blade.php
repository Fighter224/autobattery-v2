{{-- A payment or receipt picture, sent inside the page: the files themselves are never public. --}}
<div style="text-align:center">
    @if ($state === 'ok')
        <img src="{{ $src }}" alt="Picture of the payment or receipt" style="max-width:100%;max-height:70vh;margin:0 auto;border-radius:8px">
        @if ($from === 'hq')
            <p style="margin-top:8px;font-size:.85rem;color:#52525b">Shown from HQ's copy.</p>
        @endif
    @elseif ($state === 'none')
        <p style="padding:24px 0">{{ $none }}</p>
    @elseif ($state === 'missing')
        <p style="padding:24px 0">The picture file is missing, and HQ has no copy of it.</p>
    @else
        <div role="alert" style="padding:24px 16px">
            <strong style="font-size:1.15rem;color:#9f1239">Picture can't be fetched</strong>
            <p style="margin:8px 0 0">The system that took it and HQ can't be reached right now. Press Try again when they are back.</p>
        </div>
    @endif
</div>
