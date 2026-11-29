<?php

namespace Database\Seeders;

use App\Jobs\AnalyzeInvoice;
use App\Models\InvoiceInboxItem;
use Illuminate\Database\Seeder;

class InvoiceInboxItemSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment(['local', 'testing'])) {
            $item = InvoiceInboxItem::factory()->create();
            AnalyzeInvoice::dispatch($item->id);
        }
    }
}
