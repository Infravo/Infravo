<?php

namespace Tests\Feature;

use App\DomainAttachments;
use App\Models\DocumentApproval;
use App\Models\JobTitle;
use App\Models\Role;
use App\Models\User;
use App\Notifications\DocumentApprovalNotification;
use Database\Seeders\DocumentPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DocumentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('domain-attachments');
        Notification::fake();
    }

    private function person(string $role): User
    {
        $this->seed(DocumentPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole(Role::findByName($role, 'web'));

        return $user;
    }

    private function approver(string $limit = '2500.00'): User
    {
        $user = $this->person('document_approver');
        $title = JobTitle::factory()->withApprovalLimit($limit)->create();
        $admin = User::role('super_admin')->firstOrFail();
        $user->forceFill(['job_title_id' => $title->id])->saveForAdministration($admin);

        return $user->fresh();
    }

    private function pending(): array
    {
        $approver = $this->approver();
        $document = DocumentApproval::factory()->create(['approver_id' => $approver->id]);
        $it = User::findOrFail($document->created_by_id);
        $document->submitForApproval($it, 'Bedarf und Budget geprüft', $document->revision);

        return [$document, $it, $approver];
    }

    public function test_original_it_review_and_gf_decision_are_bound_to_exact_version_and_amount(): void
    {
        [$document, $it, $approver] = $this->pending();

        $document->decide($approver, 'approved', 'Einverstanden', $document->revision);

        $this->assertSame('approved', $document->status);
        $decision = $document->decisions()->sole();
        $this->assertSame($approver->id, $decision->actor_id);
        $this->assertSame(10000, $decision->snapshot['net_cents']);
        $this->assertSame($document->currentVersion()->sha256, $decision->snapshot['sha256']);
        $this->assertSame('Bedarf und Budget geprüft', $decision->snapshot['it_note']);
        $document->ensureApprovalValid();
        Notification::assertSentTo($approver, DocumentApprovalNotification::class);
        Notification::assertSentTo($it, DocumentApprovalNotification::class);
    }

    public function test_replacement_keeps_original_and_old_decision_but_requires_a_new_review(): void
    {
        [$document, $it, $approver] = $this->pending();
        $document->decide($approver, 'approved', null, $document->revision);
        $version = $document->currentVersion();

        $document->revise($it, ['net_eur' => '150.00', 'gross_eur' => '178.50'], UploadedFile::fake()->image('Neu.png'), $document->revision);

        $this->assertSame('draft', $document->status);
        $this->assertNull($document->approved_decision_id);
        $this->assertNull($document->reviewed_at);
        $this->assertSame(2, $document->versions()->count());
        $this->assertSame(1, $document->decisions()->count());
        $this->assertSame($version->sha256, $version->fresh()->sha256);
        Storage::disk('domain-attachments')->assertExists($version->media->getPathRelativeToRoot());
    }

    public function test_unassigned_approver_and_self_approval_are_forbidden(): void
    {
        [$document, $it] = $this->pending();
        $other = $this->approver();
        $this->assertFalse($document->canDecide($other));
        $this->assertFalse(Gate::forUser($other)->allows('view', $document));
        $this->assertFalse($document->canDecide($it));

        $this->expectException(HttpException::class);
        $document->decide($other, 'approved', null, $document->revision);
    }

    public function test_expired_offer_cannot_be_approved_or_ordered_but_invoice_stays_payable(): void
    {
        $this->freezeTime();
        [$document, $it, $approver] = $this->pending();
        $document->decide($approver, 'approved', null, $document->revision);
        $this->travel(15)->days();

        try {
            $document->fulfill($it, 'ORDER-1', null, $document->revision);
            $this->fail('Expired offer ordered');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('valid_until', $exception->errors());
        }
        $document->expire();
        $this->assertSame('expired', $document->status);
        $invoice = DocumentApproval::factory()->invoice()->create();
        $this->travel(40)->days();
        $invoice->expire();
        $this->assertSame('draft', $invoice->fresh()->status);
    }

    public function test_rejection_and_request_for_changes_require_a_reason(): void
    {
        [$document, $it, $approver] = $this->pending();
        try {
            $document->decide($approver, 'rejected', '', $document->revision);
            $this->fail('Empty rejection accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }
        $this->assertSame(0, $document->decisions()->count());
        $document->decide($approver, 'changes_requested', 'Bitte Laufzeit klären', $document->revision);
        $this->assertSame('changes_requested', $document->status);
        Notification::assertSentTo($it, DocumentApprovalNotification::class);
    }

    public function test_changed_job_title_limit_and_tampered_file_block_fulfillment(): void
    {
        [$document, $it, $approver] = $this->pending();
        $document->decide($approver, 'approved', null, $document->revision);
        $approver->jobTitle->saveForAdministration(User::role('super_admin')->firstOrFail(), ['approval_limit_eur' => '50']);

        try {
            $document->fulfill($it, 'ORDER-2', null, $document->revision);
            $this->fail('Changed limit ignored');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        $this->assertSame('approved', $document->fresh()->status);
        file_put_contents($document->currentVersion()->media->getPath(), 'tampered');
        $this->expectException(ValidationException::class);
        $document->ensureOriginalIntact();
    }

    public function test_invoice_handover_is_separate_from_payment_and_uses_an_authorized_accountant(): void
    {
        $approver = $this->approver();
        $document = DocumentApproval::factory()->invoice()->create(['approver_id' => $approver->id]);
        $it = User::findOrFail($document->created_by_id);
        $accountant = $this->person('document_accounting');
        $document->submitForApproval($it, null, $document->revision);
        $document->decide($approver, 'approved', null, $document->revision);

        $document->fulfill($it, 'RE-Übergabe-123', $accountant->id, $document->revision);

        $this->assertSame('handed_over', $document->status);
        $this->assertSame($accountant->id, $document->accountant_id);
        $this->assertTrue(Gate::forUser($accountant)->allows('view', $document));
        Notification::assertSentTo($accountant, DocumentApprovalNotification::class);
        $document->complete($accountant, $document->revision);
        $this->assertSame('completed', $document->status);
        $this->assertDatabaseCount('budget_expenses', 0);
    }

    public function test_stale_revision_direct_save_and_attachment_deletion_are_rejected(): void
    {
        [$document, $it, $approver] = $this->pending();
        $oldRevision = $document->revision;
        $document->revise($it, ['title' => 'Neuer Titel'], null, $document->revision);
        try {
            $document->submitForApproval($it, null, $oldRevision);
            $this->fail('Stale review accepted');
        } catch (ValidationException) {
        }
        $this->assertFalse(Gate::forUser($it)->allows('deleteAttachment', $document));
        $this->expectException(ValidationException::class);
        $document->forceFill(['status' => 'approved'])->saveQuietly();
    }

    public function test_duplicate_invoice_and_invalid_original_do_not_create_new_documents(): void
    {
        $document = DocumentApproval::factory()->invoice()->create();
        $it = User::findOrFail($document->created_by_id);
        try {
            DocumentApproval::open($it, [...$document->getAttributes(), 'net_eur' => '100', 'gross_eur' => '119'], UploadedFile::fake()->image('doppelt.png'));
            $this->fail('Duplicate invoice accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reference', $exception->errors());
        }
        $this->assertDatabaseCount('document_approvals', 1);
        try {
            DocumentApproval::open($it, $document->getAttributes(), UploadedFile::fake()->createWithContent('fake.pdf', '<script>bad</script>'));
            $this->fail('Invalid PDF accepted');
        } catch (ValidationException) {
        }
        $this->assertDatabaseCount('document_approvals', 1);
        Notification::assertNothingSent();
    }

    public function test_unchanged_edit_preserves_approval_and_explicit_restart_requires_new_review(): void
    {
        [$document, $it, $approver] = $this->pending();
        $document->decide($approver, 'approved', null, $document->revision);
        $revision = $document->revision;
        $decision = $document->approved_decision_id;

        $document->revise($it, ['title' => $document->title], null, $revision);

        $this->assertSame('approved', $document->status);
        $this->assertSame($decision, $document->approved_decision_id);
        $document->revise($it, [], null, $revision, true);
        $this->assertSame('draft', $document->status);
        $this->assertNull($document->approved_decision_id);
    }

    public function test_even_an_administrator_with_sufficient_limit_cannot_approve_own_document(): void
    {
        $actor = $this->approver();
        $actor->assignRole(Role::findOrCreate('super_admin', 'web'));
        $data = DocumentApproval::factory()->raw(['approver_id' => $actor->id]);

        try {
            DocumentApproval::open($actor, $data, UploadedFile::fake()->image('Original.png'));
            $this->fail('Self approval accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('approver_id', $exception->errors());
        }
        $this->assertDatabaseCount('document_approvals', 0);
        Notification::assertNothingSent();
    }

    public function test_structured_invoice_xml_is_preserved_as_original_without_parsing_or_conversion(): void
    {
        $document = DocumentApproval::factory()->invoice()->create();
        $it = User::findOrFail($document->created_by_id);
        $xml = '<?xml version="1.0" encoding="UTF-8"?><Invoice><ID>RE-123</ID></Invoice>';

        $document->revise($it, [], UploadedFile::fake()->createWithContent('Rechnung.xml', $xml), $document->revision);

        $this->assertSame($xml, file_get_contents($document->currentVersion()->media->getPath()));
        $this->assertSame(hash('sha256', $xml), $document->currentVersion()->sha256);
        $this->assertNull(DomainAttachments::previewType($document->currentVersion()->media));
    }
}
