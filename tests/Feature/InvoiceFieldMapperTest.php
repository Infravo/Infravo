<?php

namespace Tests\Feature;

use App\Filament\Resources\InvoiceInboxItems\Pages\ViewInvoiceInboxItem;
use App\InvoiceExtractor;
use App\InvoiceFieldMapper;
use App\InvoiceIntake;
use App\Jobs\AnalyzeInvoice;
use App\Models\InvoiceInboxItem;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InvoiceFieldMapperTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['invoices.fields.enabled' => true, 'invoices.fields.url' => 'http://ollama:11434', 'invoices.fields.model' => 'qwen3:1.7b']);
        Http::preventStrayRequests();
    }

    private function fields(array $overrides = []): array
    {
        return array_replace(array_fill_keys(array_keys(InvoiceFieldMapper::LABELS), ['value' => null, 'source' => null]), $overrides);
    }

    private function response(array $fields): array
    {
        return ['done' => true, 'done_reason' => 'stop', 'message' => ['content' => json_encode($this->fields($fields), JSON_THROW_ON_ERROR)]];
    }

    public function test_local_model_extracts_values_with_literal_sources_and_no_file_upload(): void
    {
        $text = "Beispiel IT GmbH\nRechnung Nr.: 2015-1234\nDatum: 07.08.2015\nNettobetrag: 1.000,00 €\nUmsatzsteuer 19%: 190,00 €\nGesamtbetrag: 1190,00 €\nBitte begleichen Sie den Betrag bis zum 14.08.2015.";
        Http::fake(['http://ollama:11434/api/chat' => Http::response($this->response([
            'supplier_name' => ['value' => 'Beispiel IT GmbH', 'source' => 'Beispiel IT GmbH'],
            'reference' => ['value' => '2015-1234', 'source' => 'Rechnung Nr.: 2015-1234'],
            'issued_on' => ['value' => '2015-08-07', 'source' => 'Datum: 07.08.2015'],
            'payment_due_on' => ['value' => '2015-08-14', 'source' => 'Bitte begleichen Sie den Betrag bis zum 14.08.2015.'],
            'net_eur' => ['value' => '1000.00', 'source' => 'Nettobetrag: 1.000,00 €'],
            'gross_eur' => ['value' => '1190.00', 'source' => 'Gesamtbetrag: 1190,00 €'],
            'vat_eur' => ['value' => '190.00', 'source' => 'Umsatzsteuer 19%: 190,00 €'],
            'source_currency' => ['value' => 'EUR', 'source' => 'Nettobetrag: 1.000,00 €'],
        ]))]);

        $result = app(InvoiceFieldMapper::class)->map($text);

        $this->assertSame('complete', $result['status']);
        $this->assertSame(['supplier_name' => 'Beispiel IT GmbH', 'reference' => '2015-1234', 'net_eur' => '1000.00', 'gross_eur' => '1190.00', 'vat_eur' => '190.00', 'source_currency' => 'EUR', 'issued_on' => '2015-08-07', 'payment_due_on' => '2015-08-14'], $result['data']);
        $this->assertSame('Rechnung Nr.: 2015-1234', $result['evidence']['reference']);
        $this->assertSame([], $result['warnings']);
        Http::assertSent(fn ($request): bool => $request->url() === 'http://ollama:11434/api/chat' && $request['think'] === false && $request['stream'] === false
            && $request['format']['additionalProperties'] === false && ! isset($request['images']) && str_contains($request['messages'][1]['content'], $text));
        Http::assertSentCount(1);
    }

    #[DataProvider('unprovenFields')]
    public function test_unproven_or_mislabelled_values_remain_empty(string $field, string $text, string $value, string $source): void
    {
        Http::fake(['http://ollama:11434/api/chat' => Http::response($this->response([$field => compact('value', 'source')]))]);

        $result = app(InvoiceFieldMapper::class)->map($text);

        $this->assertSame('complete', $result['status']);
        $this->assertSame([], $result['data']);
        $this->assertSame([], $result['evidence']);
        $this->assertNotEmpty($result['warnings']);
    }

    public static function unprovenFields(): array
    {
        return [
            'invented quote' => ['reference', 'Rechnung Nr.: R-10', 'R-20', 'Rechnung Nr.: R-20'],
            'invented value' => ['reference', 'Rechnung Nr.: R-10', 'R-20', 'Rechnung Nr.: R-10'],
            'order number' => ['reference', 'Auftragsnummer: A-1234', 'A-1234', 'Auftragsnummer: A-1234'],
            'recipient' => ['supplier_name', 'Rechnung an: Unsere Firma GmbH', 'Unsere Firma GmbH', 'Rechnung an: Unsere Firma GmbH'],
            'address mixed with company' => ['supplier_name', 'Firmenname ~ Musterstraße 51 - 12345 Stadt Firmenname', 'Musterstraße 51 - 12345 Stadt Firmenname', 'Firmenname ~ Musterstraße 51 - 12345 Stadt Firmenname'],
            'recipient in merged address columns' => ['supplier_name', "Firmenname ~ Musterstraße 51 - 12345 Stadt Firmenname\n\nMusterstraße 51\n\nMustermann GmbH 12345 Stadt\n\nHerrn Max Mustermann", 'Mustermann GmbH', "Firmenname ~ Musterstraße 51 - 12345 Stadt Firmenname\n\nMusterstraße 51\n\nMustermann GmbH 12345 Stadt"],
            'recipient with a short literal quote' => ['supplier_name', "Mustermann GmbH 12345 Stadt\n\nHerrn Max Mustermann\n\n12345 Stadthausen", 'Mustermann GmbH', 'Mustermann GmbH'],
            'order date' => ['issued_on', 'Bestelldatum: 02/10/2019', '2019-10-02', 'Bestelldatum: 02/10/2019'],
            'shipping date' => ['issued_on', 'Versanddatum: 02/10/2019', '2019-10-02', 'Versanddatum: 02/10/2019'],
            'invalid calendar date' => ['issued_on', 'Datum: 31.02.2026', '2026-02-31', 'Datum: 31.02.2026'],
            'invented amount' => ['gross_eur', 'Gesamtbetrag: 100,00 EUR', '119.00', 'Gesamtbetrag: 100,00 EUR'],
            'tax percentage as amount' => ['vat_eur', 'Umsatzsteuer 19%: 228,64', '19.00', 'Umsatzsteuer 19%: 228,64'],
            'invented currency' => ['source_currency', 'Rechnung: 100,00', 'EUR', 'Rechnung: 100,00'],
        ];
    }

    public function test_sender_repeated_in_footer_is_accepted_despite_an_ambiguous_header(): void
    {
        $text = "Beispiel IT GmbH\nHerrn Max Muster\n12345 Beispielstadt\nRechnung\nBeispiel IT GmbH, Kundenservice\nGeschäftsführung: Max Beispiel";
        Http::fake(['http://ollama:11434/api/chat' => Http::response($this->response([
            'supplier_name' => ['value' => 'Beispiel IT GmbH', 'source' => 'Beispiel IT GmbH, Kundenservice'],
        ]))]);

        $result = app(InvoiceFieldMapper::class)->map($text);

        $this->assertSame(['supplier_name' => 'Beispiel IT GmbH'], $result['data']);
        $this->assertSame([], $result['warnings']);
    }

    public function test_conflicting_totals_are_flagged_without_inventing_a_gross_amount(): void
    {
        $text = "Summe Postionen 1203,42\nUmsatzsteuer 19% 228.64\nEndbetrag 1203,42";
        Http::fake(['http://ollama:11434/api/chat' => Http::response($this->response([
            'net_eur' => ['value' => '1203.42', 'source' => 'Summe Postionen 1203,42'],
            'vat_eur' => ['value' => '228.64', 'source' => 'Umsatzsteuer 19% 228.64'],
            'gross_eur' => ['value' => '1203.42', 'source' => 'Endbetrag 1203,42'],
        ]))]);

        $result = app(InvoiceFieldMapper::class)->map($text);

        $this->assertSame(['net_eur' => '1203.42', 'vat_eur' => '228.64'], $result['data']);
        $this->assertArrayNotHasKey('gross_eur', $result['evidence']);
        $this->assertStringContainsString('contradict each other', $result['warnings'][0]);
    }

    public function test_payment_date_before_invoice_date_is_not_proposed(): void
    {
        $text = "Rechnungsdatum 23.10.2026\nZahlbar bis 22.10.2026";
        Http::fake(['http://ollama:11434/api/chat' => Http::response($this->response([
            'issued_on' => ['value' => '2026-10-23', 'source' => 'Rechnungsdatum 23.10.2026'],
            'payment_due_on' => ['value' => '2026-10-22', 'source' => 'Zahlbar bis 22.10.2026'],
        ]))]);

        $result = app(InvoiceFieldMapper::class)->map($text);

        $this->assertSame(['issued_on' => '2026-10-23'], $result['data']);
        $this->assertStringContainsString('before the document date', $result['warnings'][0]);
    }

    #[DataProvider('invalidResponses')]
    public function test_invalid_or_unavailable_model_responses_use_explicit_fallback(array|string $body, int $status): void
    {
        Http::fake(['http://ollama:11434/api/chat' => Http::response($body, $status)]);

        $result = app(InvoiceFieldMapper::class)->map('Rechnungsnummer: R-123');

        $this->assertSame('fallback', $result['status']);
        $this->assertSame([], $result['data']);
        $this->assertStringContainsString('rule-based suggestions', $result['warnings'][0]);
        $this->assertStringNotContainsString('secret-model-debug', json_encode($result));
    }

    public static function invalidResponses(): array
    {
        return [
            'server error' => ['secret-model-debug', 503],
            'invalid JSON content' => [['done' => true, 'message' => ['content' => '{broken']], 200],
            'incomplete generation' => [['done' => false, 'message' => ['content' => '{}']], 200],
            'truncated output' => [['done' => true, 'done_reason' => 'length', 'message' => ['content' => '{}']], 200],
            'missing schema fields' => [['done' => true, 'message' => ['content' => '{}']], 200],
        ];
    }

    public function test_public_endpoint_and_oversized_text_never_receive_invoice_data(): void
    {
        config(['invoices.fields.url' => 'https://external.example']);
        $this->assertSame('fallback', app(InvoiceFieldMapper::class)->map('Private invoice')['status']);
        config(['invoices.fields.url' => 'http://ollama:11434']);
        $this->assertSame('fallback', app(InvoiceFieldMapper::class)->map(str_repeat('x', 24001))['status']);

        Http::assertNothingSent();
    }

    public function test_provider_failure_preserves_ocr_and_marks_rule_based_suggestions_for_review(): void
    {
        Storage::fake('invoice-inbox');
        Queue::fake();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        config(['invoices.ocr_url' => 'http://ocr:8080']);
        Http::fake([
            'http://ocr:8080/extract' => Http::response(['text' => 'Nettobetrag: 100,00 EUR', 'method' => 'local-ocr']),
            'http://ollama:11434/api/chat' => Http::response([], 503),
        ]);
        $invoice = app(InvoiceIntake::class)->upload($user, UploadedFile::fake()->image('Rechnung.png'));

        (new AnalyzeInvoice($invoice->id))->handle(app(InvoiceExtractor::class));

        $invoice->refresh();
        $this->assertSame('review', $invoice->status);
        $this->assertSame('Nettobetrag: 100,00 EUR', $invoice->extracted_text);
        $this->assertSame('100.00', $invoice->suggested_data['net_eur']);
        $this->assertSame('fallback', $invoice->suggested_data['_extraction']['status']);
        $this->assertDatabaseCount('budget_expenses', 0);
        $this->assertDatabaseCount('document_approvals', 0);
        Queue::assertPushed(AnalyzeInvoice::class, 1);
    }

    public function test_successful_model_mapping_is_persisted_by_the_existing_job_without_creating_approvals(): void
    {
        Storage::fake('invoice-inbox');
        Queue::fake();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        config(['invoices.ocr_url' => 'http://ocr:8080']);
        Http::fake([
            'http://ocr:8080/extract' => Http::response(['text' => "Rechnung Nr.: 2015-1234\nDatum: 07.08.2015", 'method' => 'local-ocr']),
            'http://ollama:11434/api/chat' => Http::response($this->response([
                'reference' => ['value' => '2015-1234', 'source' => 'Rechnung Nr.: 2015-1234'],
                'issued_on' => ['value' => '2015-08-07', 'source' => 'Datum: 07.08.2015'],
            ])),
        ]);
        $invoice = app(InvoiceIntake::class)->upload($user, UploadedFile::fake()->image('Rechnung.png'));

        (new AnalyzeInvoice($invoice->id))->handle(app(InvoiceExtractor::class));

        $invoice->refresh();
        $this->assertSame('review', $invoice->status);
        $this->assertSame('Local OCR + qwen3:1.7b', $invoice->extraction_method);
        $this->assertSame('2015-1234', $invoice->suggested_data['reference']);
        $this->assertSame('2015-08-07', $invoice->suggested_data['issued_on']);
        $this->assertSame('Rechnung Nr.: 2015-1234', $invoice->suggested_data['_extraction']['evidence']['reference']);
        $this->assertNull($invoice->processing_token);
        $this->assertDatabaseCount('document_approvals', 0);
        Queue::assertPushed(AnalyzeInvoice::class, 1);
    }

    public function test_connection_failure_returns_a_review_warning_without_leaking_exception_details(): void
    {
        Http::fake(['http://ollama:11434/api/chat' => Http::failedConnection('private-connection-debug')]);

        $result = app(InvoiceFieldMapper::class)->map('Rechnung Nr.: R-10');

        $this->assertSame('fallback', $result['status']);
        $this->assertStringNotContainsString('private-connection-debug', json_encode($result));
    }

    public function test_xml_is_extracted_directly_without_sending_it_to_the_model(): void
    {
        Storage::fake('invoice-inbox');
        $invoice = InvoiceInboxItem::factory()->create();

        $result = app(InvoiceExtractor::class)->extract($invoice);

        $this->assertSame('XML', $result['method']);
        $this->assertSame('100.00', $result['data']['net_eur']);
        Http::assertNothingSent();
    }

    public function test_literal_evidence_and_warnings_render_escaped_for_invoice_reviewers(): void
    {
        Storage::fake('invoice-inbox');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $source = '<script>alert("invoice")</script>';
        $invoice = InvoiceInboxItem::factory()->create(['status' => 'review', 'suggested_data' => ['vat_eur' => '19.00', 'service_on' => '2026-10-01', '_extraction' => [
            'model' => 'qwen3:1.7b', 'status' => 'complete', 'data' => ['supplier_name' => $source],
            'evidence' => ['supplier_name' => $source], 'warnings' => ['Beträge widersprechen sich.'],
        ]]]);

        Livewire::test(ViewInvoiceInboxItem::class, ['record' => $invoice->id])->assertSee('Text evidence from the local AI')
            ->assertSee('19.00')->assertSee('1 Oct 2026')->assertDontSee('qwen3:1.7b')
            ->assertSee('Beträge widersprechen sich.')->assertSee(e($source), escape: false)->assertDontSee($source, escape: false);
        $this->get('/infravo/document-approvals/create?inbox_item_id='.$invoice->id)->assertOk()
            ->assertSee('Beträge widersprechen sich.')->assertSee(e($source), escape: false)->assertDontSee($source, escape: false);
    }

    public function test_retry_does_not_display_evidence_or_warnings_from_a_previous_run(): void
    {
        Storage::fake('invoice-inbox');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $invoice = InvoiceInboxItem::factory()->create(['status' => 'processing', 'suggested_data' => ['_extraction' => [
            'model' => 'qwen3:4b', 'evidence' => ['supplier_name' => 'Alte Firma GmbH'],
            'data' => ['supplier_name' => 'Alte Firma GmbH'], 'warnings' => ['Alter Prüfhinweis'],
        ]]]);

        $page = Livewire::test(ViewInvoiceInboxItem::class, ['record' => $invoice->id])
            ->assertDontSee('Alte Firma GmbH')->assertDontSee('Alter Prüfhinweis');
        $invoice->update(['status' => 'failed']);
        $page->call('refreshExtraction')->assertSee('Extraction failed')
            ->assertDontSee('Alte Firma GmbH')->assertDontSee('Alter Prüfhinweis');
    }
}
