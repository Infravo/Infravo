<?php

namespace Database\Factories;

use App\Models\InvoiceInboxFile;
use App\Models\InvoiceInboxItem;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Storage;

/**
 * @extends Factory<InvoiceInboxFile>
 */
class InvoiceInboxFileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'invoice_inbox_item_id' => InvoiceInboxItem::factory(), 'original_filename' => 'Unterlage.pdf',
            'source_path' => 'mail-files/'.fake()->uuid().'.bin', 'mime_type' => 'application/pdf',
            'sha256' => hash('sha256', "%PDF-1.4\nMail fixture\n%%EOF"), 'is_processable' => true, 'attachments_status' => 'ready',
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (InvoiceInboxFile $file): void {
            Storage::disk('invoice-inbox')->put($file->source_path, "%PDF-1.4\nMail fixture\n%%EOF");
        });
    }
}
