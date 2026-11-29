<?php

namespace Tests\Feature;

use App\DomainAttachments;
use App\Filament\Resources\DocumentApprovals\Pages\CreateDocumentApproval;
use App\Filament\Resources\DocumentApprovals\Pages\EditDocumentApproval;
use App\Filament\Resources\DocumentApprovals\Pages\ViewDocumentApproval;
use App\Models\DocumentApproval;
use App\Models\JobTitle;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DocumentPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class DocumentResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('domain-attachments');
        Notification::fake();
    }

    private function document(): array
    {
        $this->seed(DocumentPermissionsSeeder::class);
        $approver = User::factory()->create();
        $approver->assignRole('document_approver');
        $title = JobTitle::factory()->withApprovalLimit()->create();
        $approver->forceFill(['job_title_id' => $title->id])->saveForAdministration(User::role('super_admin')->firstOrFail());
        $document = DocumentApproval::factory()->create(['approver_id' => $approver->id]);
        $it = User::findOrFail($document->created_by_id);
        $this->actingAs($it);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        return [$document, $it, $approver->fresh()];
    }

    public function test_native_pages_render_and_it_can_create_and_edit_without_forging_status(): void
    {
        [$document, $it] = $this->document();
        $this->get('/infravo/document-approvals')->assertOk()->assertSee('Document Approvals');
        $this->get('/infravo/document-approvals/create')->assertOk()->assertSee('Original file');
        $this->get('/infravo/document-approvals/'.$document->id)->assertOk()->assertSee('Complete IT review');
        Livewire::test(EditDocumentApproval::class, ['record' => $document->id])
            ->fillForm(['title' => 'Geprüfter neuer Titel'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Geprüfter neuer Titel', $document->fresh()->title);
        $this->assertSame('draft', $document->fresh()->status);
        Notification::assertNothingSent();
    }

    public function test_assigned_gf_can_decide_in_native_page_but_other_gf_cannot_access_document(): void
    {
        [$document, $it, $approver] = $this->document();
        $document->submitForApproval($it, null, $document->revision);
        $this->actingAs($approver);

        $this->get('/infravo/document-approvals/'.$document->id)->assertOk()->assertSee('Approve');
        Livewire::test(ViewDocumentApproval::class, ['record' => $document->id])
            ->callAction('approved', ['reason' => 'In Ordnung'])->assertHasNoActionErrors();

        $this->assertSame('approved', $document->fresh()->status);
        $other = User::factory()->create();
        $other->assignRole('document_approver');
        $this->actingAs($other);
        $this->get('/infravo/document-approvals/'.$document->id)->assertNotFound();
        $this->assertFalse(Gate::forUser($other)->allows('view', $document));
    }

    public function test_private_original_sheet_and_bundle_cannot_be_read_by_unrelated_users(): void
    {
        [$document, $it, $approver] = $this->document();
        $document->submitForApproval($it, null, $document->revision);
        $document->decide($approver, 'approved', null, $document->revision);
        $decision = $document->decisions()->sole();
        $original = DomainAttachments::url($document, $document->currentVersion()->media);
        $sheet = route('infravo.documents.sheet', ['document' => $document, 'decision' => $decision]);
        $bundle = route('infravo.documents.bundle', ['document' => $document]);

        $this->get($original)->assertOk();
        $this->get($sheet)->assertOk()->assertSee('Internal approval record')->assertSee('€100.00');
        $this->get($bundle)->assertOk()->assertDownload($document->number.'-Freigabepaket.zip');

        $foreign = User::factory()->create();
        $foreign->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($foreign);
        $this->get($original)->assertForbidden();
        $this->get($sheet)->assertForbidden();
        $this->get($bundle)->assertForbidden();
    }

    public function test_comment_markup_is_escaped_and_decision_and_original_cannot_be_edited(): void
    {
        [$document, $it, $approver] = $this->document();
        $document->submitForApproval($it, null, $document->revision);
        $document->decide($approver, 'approved', null, $document->revision);
        $document->addComment($it, '<script>alert(1)</script> Rückfrage');

        $this->get('/infravo/document-approvals/'.$document->id)->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
        $this->assertFalse(Gate::forUser($it)->allows('deleteAttachment', $document));
        $this->expectException(ValidationException::class);
        $document->decisions()->sole()->update(['reason' => 'nachträglich']);
    }

    public function test_an_open_gf_page_cannot_approve_an_unseen_new_revision(): void
    {
        [$document, $it, $approver] = $this->document();
        $document->submitForApproval($it, null, $document->revision);
        $this->actingAs($approver);
        $page = Livewire::test(ViewDocumentApproval::class, ['record' => $document->id]);
        $document->revise($it, ['title' => 'Neuer Prüfstand'], null, $document->revision);
        $document->submitForApproval($it, null, $document->revision);

        $page->callAction('approved', ['reason' => 'Alte Seite']);

        $this->assertSame('awaiting_approval', $document->fresh()->status);
        $this->assertDatabaseCount('document_decisions', 0);
    }

    public function test_native_create_form_saves_original_and_ignores_forged_workflow_fields(): void
    {
        [$document, $it] = $this->document();

        Livewire::test(CreateDocumentApproval::class)->fillForm([
            'title' => 'Neues Angebot', 'type' => 'offer', 'supplier_name' => 'Testanbieter', 'reference' => 'NEU-1',
            'cost_center' => 'IT-200', 'net_eur' => '123,45', 'gross_eur' => '146,91',
            'issued_on' => today()->toDateString(), 'valid_until' => today()->addDays(14)->toDateString(),
            'original_file' => UploadedFile::fake()->image('Neues-Angebot.png'),
        ])->set('data.status', 'approved')->call('create')->assertHasNoFormErrors();

        $created = DocumentApproval::where('reference', 'NEU-1')->sole();
        $this->assertSame('draft', $created->status);
        $this->assertSame($it->id, $created->created_by_id);
        $this->assertSame(12345, $created->net_cents);
        $this->assertSame(1, $created->versions()->count());
        Notification::assertNothingSent();
    }
}
