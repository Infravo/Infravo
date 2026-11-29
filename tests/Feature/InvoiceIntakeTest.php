<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\ContractBilling;
use App\DashboardMetrics;
use App\InvoiceAccounting;
use App\InvoiceExtractor;
use App\InvoiceIntake;
use App\InvoiceMailbox;
use App\Jobs\AnalyzeInvoice;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\DocumentApproval;
use App\Models\InvoiceInboxItem;
use App\Models\JobTitle;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DocumentPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class InvoiceIntakeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-23 12:00:00'));
        Storage::fake('invoice-inbox');
        Storage::fake('domain-attachments');
        Queue::fake();
        Notification::fake();
        Http::preventStrayRequests();
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        return $user;
    }

    private function xml(): string
    {
        return '<?xml version="1.0"?><Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:c="urn:test"><c:ID>RE-1234</c:ID><c:IssueDate>2026-10-01</c:IssueDate><c:DueDate>2026-10-31</c:DueDate><c:DocumentCurrencyCode>EUR</c:DocumentCurrencyCode><c:AccountingSupplierParty><c:Party><c:PartyLegalEntity><c:RegistrationName>Example IT GmbH</c:RegistrationName></c:PartyLegalEntity></c:Party></c:AccountingSupplierParty><c:LegalMonetaryTotal><c:TaxExclusiveAmount>100.00</c:TaxExclusiveAmount><c:TaxInclusiveAmount>119.00</c:TaxInclusiveAmount></c:LegalMonetaryTotal></Invoice>';
    }

    public function test_upload_is_private_deduplicated_and_extraction_does_not_create_accounting_records(): void
    {
        $admin = $this->administrator();
        $item = app(InvoiceIntake::class)->upload($admin, UploadedFile::fake()->createWithContent('Rechnung.xml', $this->xml()));
        $duplicate = app(InvoiceIntake::class)->upload($admin, UploadedFile::fake()->createWithContent('Kopie.xml', $this->xml()));
        (new AnalyzeInvoice($item->id))->handle(app(InvoiceExtractor::class));

        $this->assertSame($item->id, $duplicate->id);
        $this->assertDatabaseCount('invoice_inbox_items', 1);
        $this->assertDatabaseCount('document_approvals', 0);
        $this->assertDatabaseCount('budget_expenses', 0);
        $this->assertSame('review', $item->fresh()->status);
        $this->assertSame('100.00', $item->fresh()->suggested_data['net_eur']);
        $this->assertSame('Example IT GmbH', $item->fresh()->suggested_data['supplier_name']);
        Storage::disk('invoice-inbox')->assertExists($item->source_path);
        Queue::assertPushed(AnalyzeInvoice::class, 1);
        Http::assertNothingSent();
    }

    public function test_private_original_and_inbox_are_not_accessible_to_employees(): void
    {
        $item = app(InvoiceIntake::class)->upload($this->administrator(), UploadedFile::fake()->image('rechnung.png'));
        $this->actingAs(User::factory()->create());

        $this->get(route('infravo.invoices.original', ['invoice' => $item]))->assertForbidden();
        $this->get('/infravo/invoice-inbox-items')->assertForbidden();
        $this->expectException(AuthorizationException::class);
        app(InvoiceIntake::class)->upload(auth()->user(), UploadedFile::fake()->image('andere.png'));
    }

    public function test_tampered_original_is_never_previewed_or_processed(): void
    {
        $item = app(InvoiceIntake::class)->upload($this->administrator(), UploadedFile::fake()->image('rechnung.png'));
        Storage::disk('invoice-inbox')->put($item->source_path, 'tampered');

        $this->get(route('infravo.invoices.original', ['invoice' => $item, 'mode' => 'preview']))->assertStatus(409);
        (new AnalyzeInvoice($item->id))->handle(app(InvoiceExtractor::class));
        $this->assertSame('failed', $item->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_pdf_extraction_uses_only_local_endpoint_and_keeps_missing_fields_empty(): void
    {
        $this->administrator();
        config(['invoices.ocr_url' => 'http://ocr:8080', 'invoices.ocr_token' => 'local-secret']);
        Http::fake(['http://ocr:8080/extract' => Http::response(['text' => "Rechnungsnummer: R-888\nRechnungsdatum: 01.10.2026\nNettobetrag: 1.234,56 EUR\nGesamtbetrag: 1.469,13 EUR", 'method' => 'local-ocr'])]);
        $item = app(InvoiceIntake::class)->upload(auth()->user(), UploadedFile::fake()->image('scan.png'));
        (new AnalyzeInvoice($item->id))->handle(app(InvoiceExtractor::class));

        $this->assertSame('1234.56', $item->fresh()->suggested_data['net_eur']);
        $this->assertArrayNotHasKey('payment_due_on', $item->fresh()->suggested_data);
        Http::assertSent(fn ($request): bool => $request->url() === 'http://ocr:8080/extract' && $request->hasHeader('Authorization', 'Bearer local-secret'));
        Http::assertSentCount(1);
    }

    public function test_external_xml_entities_and_invalid_dates_are_not_accepted(): void
    {
        $extractor = app(InvoiceExtractor::class);
        $this->assertArrayNotHasKey('issued_on', $extractor->text('Rechnungsdatum: 31.02.2026'));
        $this->expectException(ValidationException::class);
        $extractor->xml('<!DOCTYPE Invoice [<!ENTITY x SYSTEM "file:///etc/passwd">]><Invoice>&x;</Invoice>');
    }

    public function test_review_conversion_requires_complete_metadata_and_cannot_convert_twice(): void
    {
        $admin = $this->administrator();
        $item = app(InvoiceIntake::class)->upload($admin, UploadedFile::fake()->image('rechnung.png'));
        $data = DocumentApproval::factory()->invoice()->make()->getAttributes();
        $document = app(InvoiceIntake::class)->convert($admin, $item, [...$data, 'net_eur' => '100', 'gross_eur' => '119']);

        $this->assertSame($document->id, $item->fresh()->document_approval_id);
        $this->assertSame('draft', $document->status);
        $this->assertDatabaseCount('budget_expenses', 0);
        $this->expectException(ValidationException::class);
        app(InvoiceIntake::class)->convert($admin, $item, $data);
    }

    private function approvedInvoice(array $attributes = []): array
    {
        $admin = $this->administrator();
        $this->seed(DocumentPermissionsSeeder::class);
        $approver = User::factory()->create();
        $approver->assignRole(Role::findByName('document_approver', 'web'));
        $approver->forceFill(['job_title_id' => JobTitle::factory()->withApprovalLimit('2500')->create()->id])->saveForAdministration($admin);
        $document = DocumentApproval::factory()->invoice()->create(['created_by_id' => $admin->id, 'approver_id' => $approver->id, ...$attributes]);
        $document->submitForApproval($admin, 'Betrag und Budget geprüft', $document->revision);
        $document->decide($approver->fresh(), 'approved', null, $document->revision);

        return [$document, $admin];
    }

    public function test_approved_invoice_replaces_contract_estimate_once_at_handover_and_keeps_payment_separate(): void
    {
        $this->administrator();
        $contract = Contract::factory()->create(['automatic_expenses' => true, 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-31', 'billing_anchor_on' => '2026-10-01', 'amount_cents' => 9000]);
        $line = BudgetLine::factory()->for($contract)->for(Budget::factory()->state(['year' => 2026, 'amount_basis' => 'net']))->create();
        app(ContractBilling::class)->synchronize($line);
        $expenseId = BudgetExpense::sole()->id;
        [$document, $it] = $this->approvedInvoice(['contract_id' => $contract->id, 'service_on' => '2026-10-01',
            'budget_allocations' => [['budget_line_id' => $line->id, 'contract_charge_id' => $line->charges()->sole()->id, 'amount_eur' => '100.00']]]);
        $this->assertSame(0, $line->actualCents());
        $document->fulfill($it, 'Buchhaltung 123', $it->id, $document->revision);
        app(InvoiceAccounting::class)->post($document, $it);
        app(ContractBilling::class)->synchronize($line);

        $this->assertDatabaseCount('budget_expenses', 1);
        $expense = BudgetExpense::sole();
        $this->assertSame($expenseId, $expense->id);
        $this->assertSame(10000, $expense->amount_cents);
        $this->assertSame($document->id, $expense->document_approval_id);
        $this->assertSame(10000, $line->forecastCents());
        $this->assertNull($expense->paid_on);
        $expense->update(['paid_on' => '2026-10-23']);
        $this->expectException(ValidationException::class);
        $expense->update(['amount_cents' => 1]);
    }

    public function test_credit_notes_reduce_actuals_and_do_not_overwrite_original_expenses(): void
    {
        $this->administrator();
        $line = BudgetLine::factory()->for(Budget::factory()->state(['year' => 2026, 'amount_basis' => 'gross']))->create();
        BudgetExpense::factory()->for($line, 'line')->create(['spent_on' => '2026-10-01', 'amount_cents' => 20000]);
        [$document, $it] = $this->approvedInvoice(['type' => 'credit_note', 'service_on' => '2026-10-01',
            'budget_allocations' => [['budget_line_id' => $line->id, 'amount_eur' => '119.00']]]);
        $document->fulfill($it, 'Gutschrift 456', $it->id, $document->revision);

        $this->assertDatabaseCount('budget_expenses', 2);
        $this->assertDatabaseHas('budget_expenses', ['document_approval_id' => $document->id, 'kind' => 'credit', 'amount_cents' => 11900]);
        $this->assertSame(8100, $line->actualCents());
        $this->assertSame(8100, $line->budget->actualCents());
        $this->assertSame(8100, app(DashboardMetrics::class)->budget()['actual']);
    }

    public function test_mismatched_allocation_and_unclassified_budgets_require_review(): void
    {
        $admin = $this->administrator();
        $line = BudgetLine::factory()->for(Budget::factory()->state(['year' => 2026]))->create();
        $data = DocumentApproval::factory()->invoice()->make()->getAttributes();
        $this->expectException(ValidationException::class);
        DocumentApproval::open($admin, [...$data, 'net_eur' => '100', 'gross_eur' => '119', 'service_on' => '2026-10-01',
            'budget_allocations' => [['budget_line_id' => $line->id, 'amount_eur' => '100']]], UploadedFile::fake()->image('rechnung.png'));
    }

    public function test_foreign_currency_uses_exact_reviewed_conversion_in_approval_snapshot(): void
    {
        [$document] = $this->approvedInvoice(['source_currency' => 'USD', 'source_net_eur' => '100.01', 'source_gross_eur' => '119.01', 'exchange_rate' => '0.92345678']);

        $this->assertSame(9235, $document->net_cents);
        $this->assertSame(10990, $document->gross_cents);
        $this->assertSame('USD', $document->decisions()->sole()->snapshot['source_currency']);
        $this->assertSame('0.92345678', $document->decisions()->sole()->snapshot['exchange_rate']);
    }

    public function test_new_invoice_pages_and_review_form_render_for_reviewer(): void
    {
        $admin = $this->administrator();
        $item = app(InvoiceIntake::class)->upload($admin, UploadedFile::fake()->image('rechnung.png'));
        $this->get('/infravo/invoice-inbox-items')->assertOk()->assertSee('Invoice Inbox');
        $this->get('/infravo/invoice-inbox-items/create')->assertOk();
        $this->get('/infravo/invoice-inbox-items/'.$item->id)->assertOk();
        $this->get('/infravo/document-approvals/create?inbox_item_id='.$item->id)->assertOk()->assertSee('Original from the invoice inbox');
    }

    public function test_invoice_mailbox_settings_encrypt_secrets_and_do_not_prefill_or_log_them(): void
    {
        $admin = $this->administrator();
        $settings = app(ApplicationSettings::class);
        $settings->save($admin, ['invoice_mail_enabled' => true, 'invoice_mail_tenant_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'invoice_mail_client_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'invoice_mail_client_secret' => 'synthetic-invoice-secret',
            'invoice_mailbox' => 'invoices@example.com', 'invoice_mail_start_on' => '2026-10-01'], 0);
        $settings->apply();

        $this->assertSame('synthetic-invoice-secret', config('invoices.mail.client_secret'));
        $this->assertNull($settings->formData()['invoice_mail_client_secret']);
        $this->assertStringNotContainsString('synthetic-invoice-secret', DB::table('application_settings')->value('secrets'));
        $this->assertStringNotContainsString('synthetic-invoice-secret', Activity::all()->toJson());
        $this->get('/infravo/settings?section=invoices')->assertOk()->assertDontSee('synthetic-invoice-secret');
        $settings->save($admin, ['invoice_mail_enabled' => false, 'clear_invoice_mail_secret' => true], 1);
        $this->assertNull($settings->secret('invoice_mail_client_secret'));
    }

    public function test_invoice_metadata_is_hidden_from_other_users_in_the_activity_log(): void
    {
        $admin = $this->administrator();
        $item = app(InvoiceIntake::class)->upload($admin, UploadedFile::fake()->image('private-invoice.png'));
        $this->assertTrue(Activity::where('subject_type', InvoiceInboxItem::class)->where('subject_id', $item->id)->exists());
        $this->actingAs(User::factory()->create());

        $this->assertFalse(Activity::where('subject_type', InvoiceInboxItem::class)->where('subject_id', $item->id)->exists());
    }

    public function test_split_allocations_must_sum_to_the_invoice_and_cannot_move_to_another_budget_year(): void
    {
        $admin = $this->administrator();
        $budget = Budget::factory()->create(['year' => 2026, 'amount_basis' => 'net']);
        $lines = BudgetLine::factory()->for($budget)->count(2)->create();
        $document = DocumentApproval::factory()->invoice()->create(['created_by_id' => $admin->id, 'service_on' => '2026-10-01', 'budget_allocations' => [
            ['budget_line_id' => $lines[0]->id, 'amount_eur' => '60'], ['budget_line_id' => $lines[1]->id, 'amount_eur' => '40'],
        ]]);
        $this->assertCount(2, $document->budget_allocations);
        try {
            $document->revise($admin, ['budget_allocations' => [['budget_line_id' => $lines[0]->id, 'amount_eur' => '99']]], null, $document->revision);
            $this->fail('Incomplete invoice allocation accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('budget_allocations', $exception->errors());
        }
        $this->assertCount(2, $document->fresh()->budget_allocations);
        $this->expectException(ValidationException::class);
        $document->revise($admin, ['service_on' => '2027-01-01'], null, $document->revision);
    }

    public function test_existing_unallocated_approval_fingerprints_keep_the_original_shape(): void
    {
        [$document] = $this->approvedInvoice();
        $this->assertArrayNotHasKey('budget_allocations', $document->snapshot());
        $this->assertArrayNotHasKey('source_currency', $document->snapshot());
        $document->ensureApprovalValid();
    }

    private function mailbox(): InvoiceMailbox
    {
        config(['invoices.mail' => ['enabled' => true, 'tenant_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'client_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
            'client_secret' => 'test-secret', 'mailbox' => 'invoices@example.com', 'start_on' => '2026-10-01']]);

        return app(InvoiceMailbox::class);
    }

    public function test_mailbox_import_follows_delta_pages_deduplicates_and_quarantines_invalid_attachments(): void
    {
        $mailbox = $this->mailbox();
        $base = 'https://graph.microsoft.com/v1.0/users/invoices%40example.com';
        Http::fake(function ($request) use ($base) {
            $url = $request->url();
            if (str_contains($url, '/token')) {
                return Http::response(['access_token' => 'graph-test-token']);
            }
            if (str_contains($url, '/messages/delta')) {
                return Http::response(['value' => [['id' => 'message-1', 'hasAttachments' => true, 'receivedDateTime' => '2026-10-01T12:00:00Z']], '@odata.deltaLink' => $base.'/mailFolders/inbox/messages/delta?cursor=next']);
            }
            if (str_contains($url, '/attachments?')) {
                return Http::response(['value' => [['id' => 'a1', 'name' => 'rechnung.xml', 'size' => 1024, '@odata.type' => '#microsoft.graph.fileAttachment'], ['id' => 'a2', 'name' => 'kaputt.pdf', 'size' => 10, '@odata.type' => '#microsoft.graph.fileAttachment']]]);
            }
            if (str_ends_with($url, '/$value')) {
                return Http::response("MIME-Version: 1.0\r\nSubject: Rechnung\r\n\r\nOriginal email");
            }

            return Http::response(['contentBytes' => base64_encode(str_ends_with($url, '/a1') ? $this->xml() : '<html>not pdf</html>')]);
        });

        $this->assertSame(1, $mailbox->synchronize());
        $this->assertSame(0, $mailbox->synchronize());
        $this->assertDatabaseCount('invoice_inbox_items', 1);
        $this->assertDatabaseCount('invoice_inbox_files', 2);
        $this->assertDatabaseHas('invoice_inbox_files', ['original_filename' => 'kaputt.pdf', 'is_processable' => false]);
        $this->assertStringContainsString('cursor=next', Crypt::decryptString(DB::table('invoice_mailbox_cursors')->sole()->cursor));
        $item = InvoiceInboxItem::where('original_filename', 'rechnung.xml')->sole();
        Storage::disk('invoice-inbox')->assertExists($item->email_path);
        Queue::assertPushed(AnalyzeInvoice::class, 1);
    }

    public function test_external_delta_link_is_rejected_before_token_or_request_leaves_microsoft(): void
    {
        $mailbox = $this->mailbox();
        Http::fake(['https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test']),
            'https://graph.microsoft.com/*' => Http::response(['value' => [], '@odata.nextLink' => 'https://attacker.example/v1.0/users/invoices@example.com/messages'])]);
        try {
            $mailbox->synchronize();
            $this->fail('Unsafe cursor accepted');
        } catch (ValidationException) {
            Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'attacker.example'));
        }
    }
}
