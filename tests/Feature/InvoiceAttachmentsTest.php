<?php

namespace Tests\Feature;

use App\Filament\Resources\InvoiceInboxItems\Pages\ListInvoiceInboxItems;
use App\Filament\Resources\InvoiceInboxItems\Pages\ViewInvoiceInboxItem;
use App\InvoiceAttachments;
use App\InvoiceExtractor;
use App\Jobs\AnalyzeInvoice;
use App\Models\InvoiceInboxItem;
use App\Models\Role;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class InvoiceAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private const string PDF = "%PDF-1.4\nEmbedded invoice fixture\n%%EOF";

    private function administrator(): User
    {
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    private function invoice(): InvoiceInboxItem
    {
        $invoice = InvoiceInboxItem::factory()->create(['mime_type' => 'application/pdf', 'original_filename' => 'Rechnung mit Anhängen.pdf', 'status' => 'review']);
        Storage::disk('invoice-inbox')->put($invoice->source_path, self::PDF);
        $invoice->update(['sha256' => hash('sha256', self::PDF)]);

        return $invoice;
    }

    public function test_pdf_analysis_keeps_all_embedded_files_and_retry_does_not_duplicate_them(): void
    {
        Storage::fake('invoice-inbox');
        Http::preventStrayRequests();
        $invoice = $this->invoice();
        Http::fake(['http://ocr:8080/extract' => Http::response(['text' => 'Rechnungsnummer: R-100', 'method' => 'pdf-text', 'attachments' => [
            ['filename' => 'Leistungsnachweis.pdf', 'content' => base64_encode(self::PDF)],
            ['filename' => 'metadata.xml', 'content' => base64_encode('<metadata/>')],
        ]])]);

        (new AnalyzeInvoice($invoice->id))->handle(app(InvoiceExtractor::class));
        (new AnalyzeInvoice($invoice->id))->handle(app(InvoiceExtractor::class));

        $this->assertSame('review', $invoice->fresh()->status);
        $files = $invoice->media()->orderBy('name')->get();
        $this->assertCount(2, $files);
        $this->assertSame('Leistungsnachweis.pdf', $files[0]->name);
        $this->assertSame(self::PDF, file_get_contents($files[0]->getPath()));
        $this->assertSame('application/pdf', $files[0]->mime_type);
        $this->assertSame('<metadata/>', file_get_contents($files[1]->getPath()));
        $this->assertNull($invoice->fresh()->document_approval_id);
        Http::assertSentCount(2);
    }

    public function test_detail_modal_and_index_expose_attachments_and_downloads_bypass_spa_navigation(): void
    {
        Storage::fake('invoice-inbox');
        $this->administrator();
        $invoice = $this->invoice();
        app(InvoiceAttachments::class)->store($invoice, ['attachments' => [['filename' => 'Anhang.pdf', 'content' => base64_encode(self::PDF)]]]);
        $media = $invoice->media()->sole();

        $page = Livewire::test(ViewInvoiceInboxItem::class, ['record' => $invoice->id])->assertOk()
            ->assertSee('Embedded attachments')->assertSee('Anhang.pdf');
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$page->html());
        $links = (new DOMXPath($dom))->query('//a[contains(@href, "/invoice-originals/") and @download]');
        $this->assertGreaterThanOrEqual(2, $links->length);
        foreach ($links as $link) {
            $this->assertFalse($link->hasAttribute('wire:navigate'));
            $this->assertFalse($link->hasAttribute('wire:navigate.hover'));
        }
        $page->mountAction(TestAction::make('previewInvoiceAttachment')->schemaComponent('embedded_attachments', 'infolist')->arguments(['media_id' => $media->id]))
            ->assertMountedActionModalSee('PDF preview: Anhang.pdf')
            ->assertMountedActionModalSee((string) Js::from(InvoiceAttachments::url($invoice, $media, preview: true)), false)
            ->assertMountedActionModalSee('<canvas', false);
        Livewire::test(ListInvoiceInboxItems::class)->assertCanSeeTableRecords([$invoice])->assertTableColumnStateSet('media_count', 1, $invoice);
    }

    public function test_private_downloads_return_original_bytes_and_preview_returns_a_pdf(): void
    {
        Storage::fake('invoice-inbox');
        $this->administrator();
        $invoice = $this->invoice();
        app(InvoiceAttachments::class)->store($invoice, ['attachments' => [['filename' => 'Anlage.pdf', 'content' => base64_encode(self::PDF)]]]);
        $media = $invoice->media()->sole();

        $original = $this->get(route('infravo.invoices.original', ['invoice' => $invoice, 'mode' => 'download']))
            ->assertOk()->assertDownload()->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringContainsString("filename*=utf-8''Rechnung%20mit%20Anh%C3%A4ngen.pdf", $original->headers->get('Content-Disposition'));
        $this->assertSame(self::PDF, file_get_contents($original->baseResponse->getFile()->getPathname()));
        $download = $this->get(InvoiceAttachments::url($invoice, $media))->assertOk()->assertDownload('Anlage.pdf')
            ->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(self::PDF, file_get_contents($download->baseResponse->getFile()->getPathname()));
        $this->get(InvoiceAttachments::url($invoice, $media, preview: true))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'inline; filename=Anlage.pdf');
    }

    public function test_file_routes_require_login_and_invoice_review_permission(): void
    {
        Storage::fake('invoice-inbox');
        $invoice = $this->invoice();
        app(InvoiceAttachments::class)->store($invoice, ['attachments' => [['filename' => 'Anlage.pdf', 'content' => base64_encode(self::PDF)]]]);
        $media = $invoice->media()->sole();
        $originalUrl = route('infravo.invoices.original', ['invoice' => $invoice]);
        $this->get($originalUrl)->assertRedirect();
        $this->get(InvoiceAttachments::url($invoice, $media))->assertRedirect();
        $this->actingAs(User::factory()->create());
        $this->get($originalUrl)->assertForbidden();
        $this->get(InvoiceAttachments::url($invoice, $media))->assertForbidden();
        $this->get(InvoiceAttachments::url($invoice, $media, preview: true))->assertForbidden();
    }

    public function test_an_attachment_cannot_be_requested_under_another_invoice_or_after_tampering(): void
    {
        Storage::fake('invoice-inbox');
        $this->administrator();
        $invoice = $this->invoice();
        $other = InvoiceInboxItem::factory()->create();
        app(InvoiceAttachments::class)->store($invoice, ['attachments' => [['filename' => 'Anlage.pdf', 'content' => base64_encode(self::PDF)]]]);
        $media = $invoice->media()->sole();

        $this->get(InvoiceAttachments::url($other, $media))->assertNotFound();
        Storage::disk('invoice-inbox')->put($media->getPathRelativeToRoot(), 'Changed content');
        $this->get(InvoiceAttachments::url($invoice, $media))->assertConflict();
    }

    public function test_other_formats_are_download_only_and_names_are_sanitized_and_escaped(): void
    {
        Storage::fake('invoice-inbox');
        $this->administrator();
        $invoice = $this->invoice();
        app(InvoiceAttachments::class)->store($invoice, ['attachments' => [
            ['filename' => '..\\..\\Beleg<script>.pdf', 'content' => base64_encode('<html><script>alert(1)</script></html>')],
        ]]);
        $media = $invoice->media()->sole();

        $this->assertSame('Beleg<script>.pdf', $media->name);
        Livewire::test(ViewInvoiceInboxItem::class, ['record' => $invoice->id])->assertOk()
            ->assertSee('Beleg&lt;script&gt;.pdf', false)->assertDontSee('Beleg<script>.pdf', false);
        $this->get(InvoiceAttachments::url($invoice, $media))->assertOk()->assertDownload('Beleg<script>.pdf')
            ->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(InvoiceAttachments::url($invoice, $media, preview: true))->assertUnsupportedMediaType();
    }

    public function test_invalid_payload_is_rejected_before_writing_any_attachment(): void
    {
        Storage::fake('invoice-inbox');
        $invoice = $this->invoice();
        try {
            app(InvoiceAttachments::class)->store($invoice, ['attachments' => [
                ['filename' => 'valid.pdf', 'content' => base64_encode(self::PDF)], ['filename' => 'invalid', 'content' => '!not base64!'],
            ]]);
            $this->fail('Invalid embedded file was accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('original', $exception->errors());
        }
        $this->assertDatabaseCount('media', 0);
    }

    public function test_existing_invoice_attachments_can_be_backfilled_without_changing_ocr_or_approval_data(): void
    {
        Storage::fake('invoice-inbox');
        Http::preventStrayRequests();
        $invoice = $this->invoice();
        $invoice->update(['extracted_text' => 'Existing OCR', 'suggested_data' => ['reference' => 'EXISTING-100']]);
        Http::fake(['http://ocr:8080/attachments' => Http::response(['attachments' => [['filename' => 'Nachweis.pdf', 'content' => base64_encode(self::PDF)]]])]);

        $this->artisan('invoices:extract-attachments', ['invoice' => $invoice->id])->assertSuccessful();

        $this->assertSame('review', $invoice->fresh()->status);
        $this->assertSame('Existing OCR', $invoice->fresh()->extracted_text);
        $this->assertSame(['reference' => 'EXISTING-100'], $invoice->fresh()->suggested_data);
        $this->assertSame('Nachweis.pdf', $invoice->media()->sole()->name);
        Http::assertSentCount(1);
    }

    public function test_skipped_attachments_show_a_warning_in_the_invoice_detail(): void
    {
        Storage::fake('invoice-inbox');
        Http::preventStrayRequests();
        $this->administrator();
        $invoice = $this->invoice();
        Http::fake(['http://ocr:8080/extract' => Http::response(['text' => 'Invoice text', 'attachments' => [], 'attachment_warnings' => ['Ein Anhang konnte nicht gelesen werden.']])]);

        (new AnalyzeInvoice($invoice->id))->handle(app(InvoiceExtractor::class));

        Livewire::test(ViewInvoiceInboxItem::class, ['record' => $invoice->id])->assertOk()->assertSee('Ein Anhang konnte nicht gelesen werden.');
        Http::assertSentCount(1);
    }
}
