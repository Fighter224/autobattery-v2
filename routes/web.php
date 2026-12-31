<?php

use App\Support\SystemReport;
use App\Support\Systems;
use App\Systems\Accounting\Filament\Pages\ProfitLoss;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Sales\Models\Invoice;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// The start page lists the systems on this computer.
Route::get('/', fn () => view('home', ['systems' => Systems::running()]));

// Each system has its own sign-in page; anything that asks for "the" login page goes to the list of systems.
Route::redirect('/login', '/')->name('login');

// A paper-style invoice, purchase order or supplier bill to print or save as PDF, for staff signed in to that system.
Route::get('/print/{system}/{type}/{id}', function (string $system, string $type, string $id) {
    [$owner, $model, $view, $key, $with, $label] = match ($type) {
        'invoice' => ['sales', Invoice::class, 'documents.invoice', 'invoice', ['customer', 'vehicle', 'items.warranty', 'payments'], 'invoice_number'],
        'purchase-order' => ['procurement', PurchaseOrder::class, 'documents.purchase-order', 'order', ['supplier', 'lines', 'receipts'], 'po_number'],
        'supplier-bill' => ['accounting', SupplierBill::class, 'documents.supplier-bill', 'bill', ['payments'], 'bill_number'],
        default => abort(404),
    };
    abort_unless($system === $owner && Systems::runsHere($system), 404);
    abort_unless(auth($system)->check(), 403);
    $record = $model::with($with)->findOrFail($id);

    return view('documents.print', ['view' => $view, 'data' => [$key => $record], 'title' => $record->{$label}]);
})->name('documents.print');

// Accounting's profit and loss on paper, for the period and branch chosen on the page.
Route::get('/print/accounting/profit-loss', function (Request $request) {
    abort_unless(Systems::runsHere('accounting'), 404);
    abort_unless(auth('accounting')->check(), 403);
    $report = ProfitLoss::paper($request->query());

    return view('documents.print', ['view' => 'documents.profit-loss', 'data' => $report, 'title' => 'Profit and loss '.$report['label']]);
})->name('documents.profit-loss');

// A system's report on paper, with the choices made on its Report page.
Route::get('/print/{system}/report', function (Request $request, string $system) {
    abort_unless(Systems::runsHere($system), 404);
    $user = auth($system)->user();
    abort_unless($user && $user->canAccessPanel(Filament::getPanel($system)), 403);
    Filament::setCurrentPanel(Filament::getPanel($system)); // branch accounts only get their own branch
    $report = SystemReport::make($system, $request->query());

    return view('documents.print', ['view' => 'documents.report', 'data' => $report, 'title' => $report['title']]);
})->whereIn('system', Systems::ALL)->name('documents.report');

// Messages sent before these pages' addresses were corrected still carry the old ones (they are kept for 30 days).
if (Systems::runsHere('inventory')) {
    Route::get('/inventory/incoming-orders', fn (Request $request) => redirect('/inventory/deliveries?'
        .http_build_query(['search' => $request->query('search'), 'tab' => 'all'])));
    Route::get('/inventory/stock-balances', fn (Request $request) => redirect('/inventory/stock?'.http_build_query(['search' => $request->query('search')])));
}
