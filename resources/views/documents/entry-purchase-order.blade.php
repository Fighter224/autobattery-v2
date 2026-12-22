@include('documents.purchase-order', ['order' => $getRecord()->loadMissing(['supplier', 'lines', 'receipts'])])
