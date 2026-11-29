<?php

namespace Tests\Feature;

use App\InvoiceExtractor;
use App\InvoiceIntake;
use App\InvoiceMailbox;
use App\InvoiceMailIntake;
use App\Jobs\AnalyzeInvoice;
use App\Models\DocumentApproval;
use App\Models\InvoiceInboxItem;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InvoiceEmailTest extends TestCase
{
    use RefreshDatabase;

    private const string BODY = "Weitergeleitete Nachricht\nRechnungssteller: Testversand GmbH\nGutschriftnummer: GS-2026-42\nBelegdatum: 27.10.2026\nErstattungsbetrag: 42,50 EUR\nBestellnummer: ORDER-999";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('invoice-inbox');
        Storage::fake('domain-attachments');
        Queue::fake();
        Http::preventStrayRequests();
        config(['invoices.fields.enabled' => false, 'invoices.ocr_url' => 'http://ocr:8080']);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    /** @param list<array{file:UploadedFile,key:string}> $files */
    private function message(array $files = []): InvoiceInboxItem
    {
        Storage::disk('invoice-inbox')->put('messages/refund.eml', "From: employee@example.test\r\nSubject: Fwd: Gutschrift\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n".self::BODY);

        return app(InvoiceMailIntake::class)->receive($files, [
            'mail_key' => hash('sha256', 'refund-mail'), 'email_path' => 'messages/refund.eml',
            'message_id' => 'refund-mail', 'sender' => 'employee@example.test', 'subject' => 'Fwd: Gutschrift', 'received_at' => now(),
        ]);
    }

    public function test_graph_imports_emails_without_attachments_once_and_queues_text_analysis(): void
    {
        config(['invoices.mail' => ['enabled' => true, 'tenant_id' => '11111111-1111-1111-1111-111111111111',
            'client_id' => '22222222-2222-2222-2222-222222222222', 'client_secret' => 'test-secret',
            'mailbox' => 'invoices@example.test', 'start_on' => '2026-10-01']]);
        $base = 'https://graph.microsoft.com/v1.0/users/invoices%40example.test';
        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'fake-token']),
            $base.'/mailFolders/inbox/messages/delta*' => Http::response(['value' => [
                ['id' => 'body-only', 'hasAttachments' => false, 'subject' => 'Fwd: Erstattung'],
            ], '@odata.deltaLink' => $base.'/mailFolders/inbox/messages/delta?cursor=next']),
            $base.'/messages/body-only/$value' => Http::response("From: shop@example.test\r\nSubject: Refund\r\n\r\n".self::BODY),
            $base.'/messages/body-only/attachments*' => Http::response(['value' => []]),
        ]);

        $this->assertSame(1, app(InvoiceMailbox::class)->synchronize());
        $this->assertSame(0, app(InvoiceMailbox::class)->synchronize());
        $this->assertDatabaseCount('invoice_inbox_items', 1);
        $this->assertDatabaseCount('invoice_inbox_files', 0);
        $item = InvoiceInboxItem::sole();
        $this->assertTrue($item->isEmailOriginal());
        $this->assertSame($item->originalPath(), $item->emailPath());
        Queue::assertPushed(AnalyzeInvoice::class, 1);
    }

    public function test_message_text_recognizes_refunds_without_ocr_or_inventing_missing_fields(): void
    {
        $item = $this->message();
        Http::fake(['http://ocr:8080/email' => Http::response(['text' => self::BODY])]);

        (new AnalyzeInvoice($item->id))->handle(app(InvoiceExtractor::class));

        $item->refresh();
        $this->assertSame('review', $item->status);
        $this->assertSame('E-mail text', $item->extraction_method);
        $this->assertSame(self::BODY, $item->email_body_text);
        $this->assertTrue($item->suggested_data['credit_note']);
        $this->assertSame('42.50', $item->suggested_data['gross_eur']);
        $this->assertSame('GS-2026-42', $item->suggested_data['reference']);
        $this->assertSame('Testversand GmbH', $item->suggested_data['supplier_name']);
        foreach (['net_eur', 'vat_eur', 'payment_due_on'] as $missing) {
            $this->assertArrayNotHasKey($missing, $item->suggested_data);
        }
        Http::assertSentCount(1);
        $this->assertDatabaseCount('document_approvals', 0);
        $this->assertDatabaseCount('budget_expenses', 0);
    }

    public function test_optional_message_tab_escapes_content_and_private_download_checks_access_and_integrity(): void
    {
        $this->administrator();
        $item = $this->message();
        $item->update(['status' => 'review', 'email_body_text' => '<script>alert(1)</script> Refund']);
        $this->get('/infravo/invoice-inbox-items/'.$item->id)->assertOk()->assertSee('E-mail message')->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $url = route('infravo.invoices.message', ['invoice' => $item]);
        $response = $this->get($url)->assertOk()->assertDownload('E-mail message.eml');
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->administrator();
        Storage::disk('invoice-inbox')->put($item->email_path, 'changed');
        $this->get($url)->assertStatus(409);
    }

    public function test_read_failure_is_visible_and_retry_recovers_a_message_only_entry(): void
    {
        $item = $this->message();
        Http::fake(['http://ocr:8080/email' => Http::sequence()->pushStatus(422)->push(['text' => self::BODY])]);
        (new AnalyzeInvoice($item->id))->handle(app(InvoiceExtractor::class));
        $this->assertSame('failed', $item->fresh()->status);
        $this->assertNotNull($item->fresh()->email_error);
        (new AnalyzeInvoice($item->id))->handle(app(InvoiceExtractor::class));
        $this->assertSame('review', $item->fresh()->status);
        $this->assertNull($item->fresh()->email_error);
    }

    public function test_pdf_entry_keeps_optional_message_and_can_switch_to_body_and_split_its_only_file(): void
    {
        $actor = $this->administrator();
        $item = $this->message([['key' => 'pdf-one', 'file' => UploadedFile::fake()->createWithContent('Beilage.pdf', "%PDF-1.4\nfixture\n%%EOF")]]);
        $file = $item->files()->sole();
        $this->assertSame($file->id, $item->primary_file_id);
        Http::fake(['http://ocr:8080/email' => Http::response(['text' => self::BODY]),
            'http://ocr:8080/extract' => Http::response(['text' => 'Rechnungsnummer: PDF-ONE', 'method' => 'pdf-text'])]);
        (new AnalyzeInvoice($item->id))->handle(app(InvoiceExtractor::class));
        $this->assertSame(self::BODY, $item->fresh()->email_body_text);
        $this->assertSame('PDF-ONE', $item->fresh()->suggested_data['reference']);

        app(InvoiceMailIntake::class)->selectMessage($actor, $item->fresh());
        (new AnalyzeInvoice($item->id))->handle(app(InvoiceExtractor::class));
        $split = app(InvoiceMailIntake::class)->split($actor, $item->fresh(), $file->id);
        $this->assertTrue($item->fresh()->isEmailOriginal());
        $this->assertSame(0, $item->files()->count());
        $this->assertSame(self::BODY, $split->email_body_text);
        $this->assertSame($item->email_sha256, $split->email_sha256);
        $repeat = $this->message([['key' => 'pdf-one', 'file' => UploadedFile::fake()->createWithContent('Beilage.pdf', "%PDF-1.4\nfixture\n%%EOF")]]);
        $this->assertSame(0, $repeat->files()->count());
        $this->assertSame(1, $split->files()->count());
    }

    public function test_email_original_is_preserved_in_the_approval_with_immutable_message_preview(): void
    {
        $actor = $this->administrator();
        $item = $this->message();
        Http::fake(['http://ocr:8080/email' => Http::response(['text' => self::BODY])]);
        (new AnalyzeInvoice($item->id))->handle(app(InvoiceExtractor::class));
        $document = app(InvoiceIntake::class)->convert($actor, $item->fresh(), [
            ...DocumentApproval::factory()->invoice()->make()->getAttributes(),
            'type' => 'credit_note', 'net_eur' => '35.71', 'gross_eur' => '42.50',
        ]);
        $version = $document->currentVersion();
        $this->assertSame($item->sha256, $version->sha256);
        $this->assertSame(self::BODY, $version->email_body_text);
        $this->get('/infravo/document-approvals/'.$document->id)->assertOk()->assertSee('Erstattungsbetrag: 42,50 EUR');
        $this->assertDatabaseCount('budget_expenses', 0);
    }
}
