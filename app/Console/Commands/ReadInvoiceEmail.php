<?php

namespace App\Console\Commands;

use App\InvoiceEmail;
use App\Models\InvoiceInboxItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class ReadInvoiceEmail extends Command
{
    protected $signature = 'invoices:read-email {invoice : ID of the existing invoice inbox item}';

    protected $description = 'Reads an archived e-mail message afterwards for display';

    public function handle(InvoiceEmail $email): int
    {
        $invoice = InvoiceInboxItem::findOrFail($this->argument('invoice'));
        try {
            if (blank($invoice->email_sha256)) {
                $root = realpath(Storage::disk('invoice-inbox')->path(''));
                $path = filled($invoice->email_path) ? realpath(Storage::disk('invoice-inbox')->path($invoice->email_path)) : false;
                abort_unless($root && $path && str_starts_with($path, $root.DIRECTORY_SEPARATOR) && is_file($path), 404);
                $invoice->update(['email_sha256' => hash_file('sha256', $path)]);
            }
            $email->read($invoice);
            $this->info('The e-mail message is available for display.');

            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('The e-mail could not be read. Check the local service and the original.');

            return self::FAILURE;
        }
    }
}
