<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>AutoBattery</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 0; background: #f4f4f5; color: #18181b; }
        main { max-width: 760px; margin: 8vh auto; padding: 0 24px; }
        h1 { font-size: 2rem; margin: 0 0 .25rem; }
        p { color: #52525b; margin: 0 0 2rem; }
        a.system { display: flex; align-items: center; gap: 16px; background: #fff; border-radius: 12px; padding: 18px 20px; margin-bottom: 12px;
            text-decoration: none; color: inherit; box-shadow: 0 1px 2px rgba(0,0,0,.06); border-left: 8px solid var(--c); }
        a.system:hover { box-shadow: 0 4px 12px rgba(0,0,0,.08); }
        a.system strong { font-size: 1.15rem; display: block; }
        a.system span { color: #71717a; font-size: .95rem; }
    </style>
</head>
<body>
<main>
    <h1>AutoBattery</h1>
    <p>Five linked systems, each with its own database. This computer runs:</p>
    @php($about = [
        'hq' => 'Locations and staff logins for every system; live figures from all systems',
        'procurement' => 'Suppliers, purchase orders and goods received',
        'inventory' => 'Products, stock at every location, stock movements and transfers',
        'sales' => 'Customers, vehicles, invoices, payments and warranties',
        'accounting' => 'Supplier bills and payments, operating expenses',
    ])
    @forelse ($systems as $system)
        <a class="system" href="{{ url('/'.$system) }}" style="--c: {{ \App\Support\Systems::colour($system) }}">
            <div><strong>{{ \App\Support\Systems::label($system) }}</strong><span>{{ $about[$system] }}</span></div>
        </a>
    @empty
        <p>No systems are set. Set AUTOBATTERY_SYSTEMS in .env.</p>
    @endforelse
</main>
</body>
</html>
