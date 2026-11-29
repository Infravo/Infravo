@include('filament.components.invoice-inbox-preview', [
    'invoice' => $getRecord(),
    'file' => $file ?? null,
    'primaryFileAction' => isset($file) ? $getAction('selectPrimaryFile') : null,
    'splitFileAction' => isset($file) ? $getAction('splitInvoiceFile') : null,
])
