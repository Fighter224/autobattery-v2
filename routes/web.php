<?php

use App\Support\Systems;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Sales\Models\Invoice;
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
