@include('documents.invoice', ['invoice' => $getRecord()->loadMissing(['customer', 'vehicle', 'items.warranty', 'payments'])])
