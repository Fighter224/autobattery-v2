<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <style>
        body { margin: 0; background: #fff; font-family: Arial, Helvetica, sans-serif; }
        .ab-sheet { padding: 28px 16px; }
        .ab-bar { max-width: 860px; margin: 0 auto 14px; display: flex; justify-content: flex-end; gap: 8px; }
        .ab-bar button { font: inherit; font-size: 13px; font-weight: 600; padding: 7px 16px; border: 1px solid #000; background: #fff; color: #000; cursor: pointer; }
        @media print { body { background: #fff; } .ab-sheet { padding: 0; } .ab-bar { display: none; } @page { size: A4; margin: 14mm; } }
    </style>
</head>
<body>
    <div class="ab-sheet">
        <div class="ab-bar">
            <button type="button" onclick="window.close()">Close</button>
            <button type="button" class="ab-main" onclick="window.print()">Print / Save as PDF</button>
        </div>
        @include($view, $data + ['print' => true])
    </div>
</body>
</html>
