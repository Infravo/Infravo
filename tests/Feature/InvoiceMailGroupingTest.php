<?php

namespace Tests\Feature;

use App\Filament\Resources\InvoiceInboxItems\InvoiceInboxItemResource;
use App\Filament\Resources\InvoiceInboxItems\Pages\ViewInvoiceInboxItem;
use App\InvoiceAttachments;
use App\InvoiceIntake;
use App\InvoiceMailIntake;
use App\Jobs\AnalyzeInvoice;
use App\Jobs\ExtractInvoiceFileAttachments;
use App\Models\DocumentApproval;
use App\Models\InvoiceInboxItem;
use App\Models\Role;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class InvoiceMailGroupingTest extends TestCase
{
    use RefreshDatabase;

    private const string PDF = "%PDF-1.4\nInvoice fixture\n%%EOF";

    private function administrator(): User
    {
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    /** @return list<array{file:UploadedFile,key:string}> */
    private function inputs(string $mail = 'mail-one'): array
    {
        return [
            ['key' => hash('sha256', $mail.'a'), 'file' => UploadedFile::fake()->createWithContent('Rechnung.pdf', self::PDF)],
            ['key' => hash('sha256', $mail.'b'), 'file' => UploadedFile::fake()->createWithContent('Unterlagen.pdf', self::PDF.'second')],
            ['key' => hash('sha256', $mail.'c'), 'file' => UploadedFile::fake()->createWithContent('Hinweise.txt', 'Supplementary notes')],
        ];
    }

    /** @param list<array{file:UploadedFile,key:string}>|null $inputs */
    private function receive(string $mail = 'mail-one', ?array $inputs = null): InvoiceInboxItem
    {
        Storage::disk('invoice-inbox')->put('messages/'.$mail.'.eml', 'Original MIME message');

        return app(InvoiceMailIntake::class)->receive($inputs ?? $this->inputs($mail), [
            'mail_key' => hash('sha256', $mail), 'email_path' => 'messages/'.$mail.'.eml', 'message_id' => $mail,
            'sender' => 'supplier@example.test', 'subject' => 'Rechnung und Unterlagen', 'received_at' => now(),
        ]);
    }

    public function test_one_email_is_one_inbox_with_all_files_and_repeated_import_is_idempotent(): void
    {
        Storage::fake('invoice-inbox');
        Queue::fake([AnalyzeInvoice::class, ExtractInvoiceFileAttachments::class]);
        $item = $this->receive();
        $repeat = $this->receive();

        $this->assertSame($item->id, $repeat->id);
        $this->assertDatabaseCount('invoice_inbox_items', 1);
        $this->assertDatabaseCount('invoice_inbox_files', 3);
        $this->assertSame('Rechnung.pdf', $item->original_filename);
        $this->assertSame('Hinweise.txt', $item->files()->where('is_processable', false)->sole()->original_filename);
        Queue::assertPushed(AnalyzeInvoice::class, 1);
        Queue::assertPushed(ExtractInvoiceFileAttachments::class, 2);
    }

    public function test_different_messages_with_identical_files_keep_their_own_email_context(): void
    {
        Storage::fake('invoice-inbox');
        Queue::fake([AnalyzeInvoice::class, ExtractInvoiceFileAttachments::class]);
        $first = $this->receive();
        $second = $this->receive('mail-two');

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame($first->sha256, $second->sha256);
        $this->assertNotSame($first->email_path, $second->email_path);
        $this->assertDatabaseCount('invoice_inbox_items', 2);
        Queue::assertPushed(AnalyzeInvoice::class, 2);
    }

    public function test_manual_upload_deduplicates_within_its_own_source_without_absorbing_a_whole_mail_group(): void
    {
        Storage::fake('invoice-inbox');
        Queue::fake([AnalyzeInvoice::class, ExtractInvoiceFileAttachments::class]);
        $admin = $this->administrator();
        $mail = $this->receive();

        $upload = app(InvoiceIntake::class)->upload($admin, UploadedFile::fake()->createWithContent('Kopie.pdf', self::PDF));
        $repeat = app(InvoiceIntake::class)->upload($admin, UploadedFile::fake()->createWithContent('Kopie2.pdf', self::PDF));

        $this->assertNotSame($mail->id, $upload->id);
        $this->assertSame($upload->id, $repeat->id);
        $this->assertDatabaseCount('invoice_inbox_items', 2);
        Queue::assertPushed(AnalyzeInvoice::class, 2);
    }

    public function test_split_moves_the_file_and_its_embedded_files_and_is_not_undone_by_import(): void
    {
        Storage::fake('invoice-inbox');
        Queue::fake([AnalyzeInvoice::class, ExtractInvoiceFileAttachments::class]);
        $admin = $this->administrator();
        $item = $this->receive();
        $item->update(['status' => 'review', 'suggested_data' => ['reference' => 'KEEP-100']]);
        $file = $item->files()->where('original_filename', 'Unterlagen.pdf')->sole();
        app(InvoiceAttachments::class)->store($item, ['attachments' => [['filename' => 'Nachweis.pdf', 'content' => base64_encode(self::PDF)]]], $file);
        $media = $item->media()->sole();

        $separated = app(InvoiceMailIntake::class)->split($admin, $item, $file->id);

        $this->assertSame($item->id, $separated->split_from_id);
        $this->assertSame($item->email_path, $separated->email_path);
        $this->assertSame($file->id, $separated->primary_file_id);
        $this->assertSame($separated->id, $file->fresh()->invoice_inbox_item_id);
        $this->assertSame($separated->id, $media->fresh()->model_id);
        $this->assertSame(['reference' => 'KEEP-100'], $item->fresh()->suggested_data);
        $this->get($file->fresh()->url())->assertOk()->assertDownload('Unterlagen.pdf');
        $this->get(InvoiceAttachments::url($separated, $media))->assertOk()->assertDownload('Nachweis.pdf');
        $this->get(InvoiceAttachments::url($item, $media))->assertNotFound();
        $this->receive();
        $this->assertDatabaseCount('invoice_inbox_items', 2);
        $this->assertDatabaseCount('invoice_inbox_files', 3);
        $this->assertSame($separated->id, $file->fresh()->invoice_inbox_item_id);
        Queue::assertPushed(AnalyzeInvoice::class, 2);
    }

    public function test_splitting_primary_updates_the_remaining_primary_and_restarts_its_recognition(): void
    {
        Storage::fake('invoice-inbox');
        Queue::fake([AnalyzeInvoice::class, ExtractInvoiceFileAttachments::class]);
        $admin = $this->administrator();
        $item = $this->receive();
        $item->update(['status' => 'review', 'suggested_data' => ['reference' => 'OLD']]);

        $separated = app(InvoiceMailIntake::class)->split($admin, $item, $item->primary_file_id);

        $this->assertSame('Rechnung.pdf', $separated->original_filename);
        $this->assertSame('Unterlagen.pdf', $item->fresh()->original_filename);
        $this->assertNull($item->fresh()->suggested_data);
        $this->assertSame('received', $item->fresh()->status);
        $this->assertSame(self::PDF.'second', file_get_contents($item->fresh()->originalPath()));
        Queue::assertPushed(AnalyzeInvoice::class, 2);
        Queue::assertPushed(AnalyzeInvoice::class, fn (AnalyzeInvoice $job): bool => $job->itemId === $item->id);
    }

    public function test_embedded_files_remain_scoped_to_their_pdf_even_with_identical_names_and_bytes(): void
    {
        Storage::fake('invoice-inbox');
        Queue::fake([AnalyzeInvoice::class, ExtractInvoiceFileAttachments::class]);
        $item = $this->receive();
        $response = ['attachments' => [['filename' => 'gleich.xml', 'content' => base64_encode('<metadata/>')]]];
        foreach ($item->files()->where('mime_type', 'application/pdf')->get() as $file) {
            app(InvoiceAttachments::class)->store($item, $response, $file);
            app(InvoiceAttachments::class)->store($item, $response, $file);
        }
        $this->assertSame(2, $item->media()->count());
        $this->assertSame(2, $item->media()->pluck('custom_properties')->pluck('source_file_id')->unique()->count());
        Queue::assertPushed(AnalyzeInvoice::class, 1);
    }

    public function test_per_file_attachment_processing_does_not_replace_invoice_fields(): void
    {
        Storage::fake('invoice-inbox');
        Queue::fake([AnalyzeInvoice::class, ExtractInvoiceFileAttachments::class]);
        Http::preventStrayRequests();
        $item = $this->receive();
        $item->update(['status' => 'review', 'suggested_data' => ['reference' => 'KEEP']]);
        $file = $item->files()->where('original_filename', 'Unterlagen.pdf')->sole();
        Http::fake(['http://ocr:8080/attachments' => Http::response(['attachments' => [['filename' => 'Anhang.xml', 'content' => base64_encode('<metadata/>')]]])]);

        (new ExtractInvoiceFileAttachments($file->id))->handle(app(InvoiceAttachments::class));

        $this->assertSame('ready', $file->fresh()->attachments_status);
        $this->assertSame($file->id, $item->media()->sole()->getCustomProperty('source_file_id'));
        $this->assertSame(['reference' => 'KEEP'], $item->fresh()->suggested_data);
        Http::assertSentCount(1);
        Queue::assertPushed(ExtractInvoiceFileAttachments::class, 2);
    }

    public function test_file_routes_check_login_permission_ownership_mime_and_hash(): void
    {
        Storage::fake('invoice-inbox');
        Queue::fake([AnalyzeInvoice::class, ExtractInvoiceFileAttachments::class]);
        $first = $this->receive();
        $second = $this->receive('mail-two');
        $file = $first->files()->first();
        $url = $file->url();
        $this->get($url)->assertRedirect();
        $this->actingAs(User::factory()->create());
        $this->get($url)->assertForbidden();
        $this->administrator();
        $this->get($url)->assertOk()->assertDownload('Rechnung.pdf')->assertHeader('Cache-Control', 'no-store, private');
        $this->get($file->url(preview: true))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('infravo.invoices.file', ['invoice' => $second, 'file' => $file]))->assertNotFound();
        $this->get($first->files()->where('original_filename', 'Hinweise.txt')->sole()->url(preview: true))->assertUnsupportedMediaType();
        Storage::disk('invoice-inbox')->put($file->source_path, 'Changed');
        $this->get($url)->assertConflict();
        Queue::assertPushed(AnalyzeInvoice::class, 2);
    }

    public function test_unprivileged_running_and_single_file_inboxes_cannot_be_split(): void
    {
        Storage::fake('invoice-inbox');
        Queue::fake([AnalyzeInvoice::class, ExtractInvoiceFileAttachments::class]);
        $item = $this->receive();
        $item->update(['status' => 'review']);
        try {
            app(InvoiceMailIntake::class)->split(User::factory()->create(), $item, $item->primary_file_id);
            $this->fail('Unprivileged split');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('invoice_inbox_items', 1);
        }
        $admin = $this->administrator();
        $item->update(['status' => 'processing']);
        try {
            app(InvoiceMailIntake::class)->split($admin, $item, $item->primary_file_id);
            $this->fail('In-progress split');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
        }
        $single = $this->receive('single', [$this->inputs('single')[0]]);
        $single->update(['status' => 'review']);
        try {
            app(InvoiceMailIntake::class)->split($admin, $single, $single->primary_file_id);
            $this->fail('Single-file split');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
        }
        $this->assertDatabaseCount('invoice_inbox_items', 2);
        Queue::assertPushed(AnalyzeInvoice::class, 2);
    }

    public function test_tabs_and_split_action_open_a_new_inbox(): void
    {
        Storage::fake('invoice-inbox');
        Queue::fake([AnalyzeInvoice::class, ExtractInvoiceFileAttachments::class]);
        $this->administrator();
        $item = $this->receive();
        $item->update(['status' => 'review']);
        $file = $item->files()->where('original_filename', 'Unterlagen.pdf')->sole();
        $page = Livewire::test(ViewInvoiceInboxItem::class, ['record' => $item->id])->assertOk()
            ->assertSee(['Rechnung.pdf', 'Unterlagen.pdf', 'Hinweise.txt', 'Embedded attachments', 'Split off as a separate entry'])
            ->mountAction(TestAction::make('splitInvoiceFile')->schemaComponent('original_file_'.$file->id, 'infolist'))
            ->assertMountedActionModalSee('The original e-mail stays assigned.')
            ->callMountedAction()->assertHasNoActionErrors();
        $separated = InvoiceInboxItem::where('split_from_id', $item->id)->sole();
        $page->assertRedirect(InvoiceInboxItemResource::getUrl('view', ['record' => $separated]));
        Queue::assertPushed(AnalyzeInvoice::class, 2);
    }

    public function test_an_inbox_already_linked_to_an_approval_cannot_be_split_or_change_its_primary(): void
    {
        Storage::fake('invoice-inbox');
        Queue::fake([AnalyzeInvoice::class, ExtractInvoiceFileAttachments::class]);
        $admin = $this->administrator();
        $item = $this->receive();
        $item->update(['status' => 'converted', 'document_approval_id' => DocumentApproval::factory()->create()->id]);
        try {
            app(InvoiceMailIntake::class)->split($admin, $item, $item->primary_file_id);
            $this->fail('Converted invoice was split');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
            $this->assertDatabaseCount('invoice_inbox_items', 1);
        }
        try {
            app(InvoiceMailIntake::class)->selectPrimary($admin, $item, $item->files()->where('original_filename', 'Unterlagen.pdf')->sole()->id);
            $this->fail('Converted invoice changed its primary');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
            $this->assertSame(3, $item->files()->count());
        }
        Queue::assertPushed(AnalyzeInvoice::class, 1);
    }

    public function test_failed_file_extraction_and_worker_timeout_stop_the_loading_state_with_a_visible_warning(): void
    {
        Storage::fake('invoice-inbox');
        Queue::fake([AnalyzeInvoice::class, ExtractInvoiceFileAttachments::class]);
        Http::preventStrayRequests();
        $this->administrator();
        $item = $this->receive();
        $item->update(['status' => 'review']);
        $files = $item->files()->where('mime_type', 'application/pdf')->get();
        Http::fake(['http://ocr:8080/attachments' => Http::response([], 500)]);

        (new ExtractInvoiceFileAttachments($files[0]->id))->handle(app(InvoiceAttachments::class));
        $files[1]->update(['attachments_status' => 'processing']);
        (new ExtractInvoiceFileAttachments($files[1]->id))->failed(new \RuntimeException('Synthetic timeout'));

        $this->assertSame('failed', $files[0]->fresh()->attachments_status);
        $this->assertFalse($item->hasPendingFileAttachments());
        $this->assertSame(['Processing of the PDF attachments was interrupted.'], $files[1]->fresh()->attachment_warnings);
        Livewire::test(ViewInvoiceInboxItem::class, ['record' => $item->id])->assertOk()
            ->assertSee('The embedded attachments of this file could not be read.');
        Http::assertSentCount(1);
        Queue::assertPushed(ExtractInvoiceFileAttachments::class, 2);
    }

    public function test_approval_uses_the_selected_main_file_and_keeps_all_supplementary_documents(): void
    {
        Storage::fake('invoice-inbox');
        Queue::fake([AnalyzeInvoice::class, ExtractInvoiceFileAttachments::class]);
        $admin = $this->administrator();
        $item = $this->receive();
        $item->update(['status' => 'review']);
        $data = DocumentApproval::factory()->invoice()->make()->getAttributes();

        $document = app(InvoiceIntake::class)->convert($admin, $item, [...$data, 'net_eur' => '100', 'gross_eur' => '119']);

        $this->assertSame($document->id, $item->fresh()->document_approval_id);
        $this->assertSame(3, $item->files()->count());
        $this->assertSame(hash('sha256', self::PDF), $document->currentVersion()->sha256);
        Queue::assertPushed(AnalyzeInvoice::class, 1);
    }
}
