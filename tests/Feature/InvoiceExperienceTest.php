<?php

namespace Tests\Feature;

use App\Filament\Resources\DocumentApprovals\Pages\CreateDocumentApproval;
use App\Filament\Resources\InvoiceInboxItems\Pages\ViewInvoiceInboxItem;
use App\InvoiceExtractor;
use App\Models\ExternalServiceProvider;
use App\Models\InvoiceInboxItem;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InvoiceExperienceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('invoice-inbox');
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    #[DataProvider('invoicePageTitles')]
    public function test_the_heading_uses_the_email_subject_only_for_mailbox_entries(string $source, ?string $subject, string $expected): void
    {
        $this->administrator();
        $invoice = InvoiceInboxItem::factory()->create(['source' => $source, 'subject' => $subject]);

        $response = $this->get('/infravo/invoice-inbox-items/'.$invoice->id)->assertOk();

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $heading = (new DOMXPath($document))->query('//h1[contains(concat(" ", normalize-space(@class), " "), " fi-header-heading ")]')->item(0);
        $this->assertSame($expected, trim($heading?->textContent ?? ''));
        $response->assertDontSee('<script>alert(1)</script>', false);
    }

    public static function invoicePageTitles(): array
    {
        return [
            'email subject' => ['mailbox', '  Monatsrechnung Webhosting  ', 'Monatsrechnung Webhosting'],
            'manual upload keeps filename' => ['upload', 'Betreff wird nicht verwendet', 'View test-rechnung.xml'],
            'missing subject' => ['mailbox', null, 'View test-rechnung.xml'],
            'empty subject' => ['mailbox', '   ', 'View test-rechnung.xml'],
            'subject markup is plain text' => ['mailbox', '<script>alert(1)</script>', '<script>alert(1)</script>'],
        ];
    }

    public function test_pending_extraction_shows_loading_and_refreshes_to_the_completed_data(): void
    {
        $this->administrator();
        $invoice = InvoiceInboxItem::factory()->create();
        $page = Livewire::test(ViewInvoiceInboxItem::class, ['record' => $invoice->id])
            ->assertSee('Preparing extraction')->assertDontSee('Not detected');
        $invoice->update(['status' => 'processing']);
        $page->call('refreshExtraction')->assertSee('Reading the invoice')->assertDontSee('Not detected');
        $invoice->update(['status' => 'review', 'suggested_data' => ['supplier_name' => 'Neue Firma GmbH', 'payment_due_on' => '2026-11-06']]);
        $page->call('refreshExtraction')->assertSee('Neue Firma GmbH')->assertSee('6 Nov 2026')
            ->assertDontSee('Reading the invoice')->assertSee('Review and create approval');
    }

    public function test_retry_hides_previous_suggestions_and_failure_replaces_the_loading_state(): void
    {
        $this->administrator();
        $invoice = InvoiceInboxItem::factory()->create(['status' => 'processing', 'suggested_data' => ['supplier_name' => 'Veraltete Erkennung GmbH']]);
        $page = Livewire::test(ViewInvoiceInboxItem::class, ['record' => $invoice->id])
            ->assertDontSee('Veraltete Erkennung GmbH')->assertDontSee('Not detected');
        $invoice->update(['status' => 'failed', 'error' => 'Lokaler Dienst nicht erreichbar.']);
        $page->call('refreshExtraction')->assertSee('Extraction failed')->assertSee('Read again')
            ->assertDontSee('Reading the invoice')->assertDontSee('Not detected');
    }

    public function test_recognized_amounts_use_localized_number_formatting_and_preserve_zero(): void
    {
        $this->administrator();
        $invoice = InvoiceInboxItem::factory()->create(['status' => 'review', 'suggested_data' => [
            'net_eur' => '1234.50', 'gross_eur' => '1469.06', 'vat_eur' => '234.56', 'source_currency' => 'USD',
        ]]);

        $page = Livewire::test(ViewInvoiceInboxItem::class, ['record' => $invoice->id]);

        $page->assertOk()->assertSee('1,234.50')->assertSee('1,469.06')->assertSee('234.56')->assertSee('USD');

        $invoice->update(['suggested_data' => ['net_eur' => '0.00', 'gross_eur' => '0.00', 'source_currency' => 'EUR']]);
        $page->call('refreshExtraction')->assertSee('0.00')->assertSee('Not detected');
    }

    public function test_extraction_refresh_rechecks_record_access(): void
    {
        $this->administrator();
        $invoice = InvoiceInboxItem::factory()->create();
        $page = Livewire::test(ViewInvoiceInboxItem::class, ['record' => $invoice->id]);
        $this->actingAs(User::factory()->create());
        $page->call('refreshExtraction')->assertForbidden();
    }

    public function test_scanned_invoice_recognizes_new_supplier_and_the_actual_ocr_typo_in_the_due_label(): void
    {
        $data = app(InvoiceExtractor::class)->text("Nordlicht IT Testservice GmbH\nTestweg 12 | Hamburg\nRECHNUNG AN\nInfravo Testfirma GmbH\nRechnungsdatum: 23.10.2026\nZahibar bis: 06.11.2026\nZahlungsziel: 14 Tage, ohne Abzug.");

        $this->assertSame('Nordlicht IT Testservice GmbH', $data['supplier_name']);
        $this->assertSame('2026-11-06', $data['payment_due_on']);
        $this->assertDatabaseCount('suppliers', 0);
    }

    public function test_due_date_can_be_derived_from_explicit_payment_terms_but_never_without_an_invoice_date(): void
    {
        $extractor = app(InvoiceExtractor::class);
        $data = $extractor->text("Rechnungssteller: Einzelunternehmen Beispiel\nRechnungsdatum: 23.10.2026\nZahlungsziel: 14 Tage netto");
        $this->assertSame('Einzelunternehmen Beispiel', $data['supplier_name']);
        $this->assertSame('2026-11-06', $data['payment_due_on']);
        $explicit = $extractor->text("Rechnungsdatum: 23.10.2026\nZahlungsziel: 14 Tage\nZahlbar bis: 09.11.2026");
        $this->assertSame('2026-11-09', $explicit['payment_due_on']);
        $this->assertArrayNotHasKey('payment_due_on', $extractor->text('Zahlungsziel: 14 Tage'));
        $this->assertArrayNotHasKey('payment_due_on', $extractor->text("Rechnungsdatum: 31.02.2026\nZahlungsziel: 14 Tage"));
    }

    public function test_known_recipient_is_not_mistaken_for_the_sender_and_longer_supplier_names_win(): void
    {
        Supplier::factory()->create(['name' => 'Beispiel']);
        Supplier::factory()->create(['name' => 'Beispiel Software']);
        ExternalServiceProvider::factory()->create(['name' => 'Unsere Firma GmbH']);
        $extractor = app(InvoiceExtractor::class);
        $this->assertSame('Beispiel Software', $extractor->text("Beispiel Software\nRechnung an:\nUnsere Firma GmbH")['supplier_name']);
        $this->assertArrayNotHasKey('supplier_name', $extractor->text("Unbekannter Absender\nRechnung an:\nUnsere Firma GmbH"));
    }

    public function test_review_form_displays_original_immediately_and_preselects_an_existing_supplier(): void
    {
        $this->administrator();
        $supplier = Supplier::factory()->create();
        $invoice = InvoiceInboxItem::factory()->create(['status' => 'review', 'mime_type' => 'application/pdf', 'suggested_data' => ['supplier_name' => $supplier->name, 'payment_due_on' => '2026-11-06']]);
        $this->get('/infravo/document-approvals/create?inbox_item_id='.$invoice->id)->assertOk()
            ->assertSee('Original from the invoice inbox')->assertSee('infravoPdfPreview', false)->assertDontSee('<details>', false);
        Livewire::withQueryParams(['inbox_item_id' => $invoice->id])->test(CreateDocumentApproval::class)
            ->assertFormSet(['supplier_id' => $supplier->id, 'supplier_name' => $supplier->name, 'payment_due_on' => '2026-11-06']);
    }
}
