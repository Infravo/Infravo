<?php

namespace Database\Factories;

use App\Models\InvoiceInboxItem;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Storage;

/** @extends Factory<InvoiceInboxItem> */
class InvoiceInboxItemFactory extends Factory
{
    public function definition(): array
    {
        return ['original_filename' => 'test-rechnung.xml', 'source_path' => 'originals/'.fake()->uuid().'.xml', 'mime_type' => 'application/xml',
            'sha256' => hash('sha256', fake()->uuid()), 'source' => 'upload', 'status' => 'received', 'received_at' => now(), 'suggested_data' => []];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (InvoiceInboxItem $item): void {
            $xml = '<?xml version="1.0"?><Invoice><ID>TEST-'.$item->id.'</ID><IssueDate>'.today()->toDateString().'</IssueDate><DocumentCurrencyCode>EUR</DocumentCurrencyCode><LegalMonetaryTotal><TaxExclusiveAmount>100.00</TaxExclusiveAmount><TaxInclusiveAmount>119.00</TaxInclusiveAmount></LegalMonetaryTotal></Invoice>';
            Storage::disk('invoice-inbox')->put($item->source_path, $xml);
            $item->update(['sha256' => hash('sha256', $xml)]);
        });
    }
}
