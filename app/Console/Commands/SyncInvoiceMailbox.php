<?php

namespace App\Console\Commands;

use App\InvoiceMailbox;
use App\Models\InvoiceInboxItem;
use Illuminate\Console\Command;

class SyncInvoiceMailbox extends Command
{
    protected $signature = 'invoices:sync-mailbox';

    protected $description = 'Imports new invoice attachments from the configured Microsoft 365 mailbox';

    public function handle(InvoiceMailbox $mailbox): int
    {
        InvoiceInboxItem::where('status', 'processing')->where('updated_at', '<', now()->subMinutes(10))->whereNull('document_approval_id')
            ->update(['status' => 'failed', 'processing_token' => null, 'error' => __('Processing interrupted. Please read it again.')]);
        if (! $mailbox->enabled()) {
            $this->info('Invoice mailbox retrieval is disabled.');

            return self::SUCCESS;
        }
        try {
            $this->info($mailbox->synchronize().' new invoices imported.');

            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('Mailbox retrieval failed. Check the connection and permissions in the settings.');

            return self::FAILURE;
        }
    }
}
