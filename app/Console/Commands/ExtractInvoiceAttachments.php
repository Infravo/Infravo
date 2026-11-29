<?php

namespace App\Console\Commands;

use App\InvoiceAttachments;
use App\Models\InvoiceInboxItem;
use Illuminate\Console\Command;

class ExtractInvoiceAttachments extends Command
{
    protected $signature = 'invoices:extract-attachments {invoice : ID of the existing invoice inbox item}';

    protected $description = 'Imports embedded PDF attachments afterwards without recognizing the invoice data again';

    public function handle(InvoiceAttachments $attachments): int
    {
        $invoice = InvoiceInboxItem::findOrFail($this->argument('invoice'));
        try {
            $this->info($attachments->extract($invoice).' embedded attachments available.');

            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('PDF attachments could not be read. Check the local PDF service and the original.');

            return self::FAILURE;
        }
    }
}
