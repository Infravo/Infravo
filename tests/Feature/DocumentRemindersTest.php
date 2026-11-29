<?php

namespace Tests\Feature;

use App\Models\DocumentApproval;
use App\Models\JobTitle;
use App\Models\User;
use App\Notifications\DocumentApprovalNotification;
use Carbon\Carbon;
use Database\Seeders\DocumentPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentRemindersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('domain-attachments');
        Notification::fake();
        $this->travelTo(Carbon::parse('2026-10-19 09:00:00', 'Europe/Berlin'));
    }

    private function pending(): array
    {
        $this->seed(DocumentPermissionsSeeder::class);
        $approver = User::factory()->create();
        $approver->assignRole('document_approver');
        $title = JobTitle::factory()->withApprovalLimit()->create();
        $approver->forceFill(['job_title_id' => $title->id])->saveForAdministration(User::role('super_admin')->firstOrFail());
        $document = DocumentApproval::factory()->create(['approver_id' => $approver->id]);
        $document->submitForApproval(User::findOrFail($document->created_by_id), null, $document->revision);

        return [$document, $approver->fresh()];
    }

    public function test_reminder_waits_two_business_days_and_sends_only_once_per_day(): void
    {
        [$document, $approver] = $this->pending();
        $this->travel(1)->days();
        $this->artisan('documents:remind')->assertSuccessful();
        Notification::assertSentToTimes($approver, DocumentApprovalNotification::class, 1);

        $this->travel(1)->days();
        $this->artisan('documents:remind')->assertSuccessful();
        $this->artisan('documents:remind')->assertSuccessful();

        Notification::assertSentToTimes($approver, DocumentApprovalNotification::class, 2);
        $this->assertDatabaseCount('document_reminders', 1);
    }

    public function test_reminders_stop_after_decision_or_cancel_and_stale_queued_mail_is_suppressed(): void
    {
        [$document, $approver] = $this->pending();
        $queued = new DocumentApprovalNotification($document->id, $document->revision, 'awaiting_approval', 'requested');
        $document->decide($approver, 'approved', null, $document->revision);
        $this->travel(3)->days();

        $this->artisan('documents:remind')->assertSuccessful();

        $this->assertDatabaseCount('document_reminders', 0);
        $this->assertFalse($queued->shouldSend($approver, 'mail'));
        Notification::assertSentToTimes($approver, DocumentApprovalNotification::class, 1);
    }

    public function test_deadline_reminders_escalate_to_it_and_expiry_is_announced_once(): void
    {
        [$document, $approver] = $this->pending();
        $this->travel(14)->days();

        $this->artisan('documents:remind')->assertSuccessful();
        $this->artisan('documents:remind')->assertSuccessful();

        $it = User::findOrFail($document->created_by_id);
        Notification::assertSentTo($it, DocumentApprovalNotification::class, fn ($n): bool => $n->kind === 'last_day');
        $this->assertSame(2, $document->fresh()->revision);
        $this->travel(1)->days();
        $this->artisan('documents:remind')->assertSuccessful();
        $this->artisan('documents:remind')->assertSuccessful();
        $this->assertSame('expired', $document->fresh()->status);
        Notification::assertSentTo($it, DocumentApprovalNotification::class, fn ($n): bool => $n->kind === 'expired');
        Notification::assertSentToTimes($it, DocumentApprovalNotification::class, 2);
    }

    public function test_revoked_approver_receives_no_reminder_and_it_is_informed(): void
    {
        [$document, $approver] = $this->pending();
        $queued = new DocumentApprovalNotification($document->id, $document->revision, 'awaiting_approval', 'requested');
        $approver->removeRole('document_approver');
        $this->travel(3)->days();

        $this->artisan('documents:remind')->assertSuccessful();

        $this->assertFalse($queued->shouldSend($approver, 'mail'));
        Notification::assertSentToTimes($approver, DocumentApprovalNotification::class, 1);
        Notification::assertSentTo(User::findOrFail($document->created_by_id), DocumentApprovalNotification::class,
            fn ($n): bool => $n->kind === 'approval_blocked');
    }

    public function test_modern_mail_has_infravo_branding_amounts_deadline_and_authenticated_action(): void
    {
        [$document, $approver] = $this->pending();
        $notification = new DocumentApprovalNotification($document->id, $document->revision, 'awaiting_approval', 'requested');

        $html = (string) $notification->toMail($approver)->render();

        $this->assertStringContainsString('infravo', $html);
        $this->assertStringContainsString('Your approval is needed', $html);
        $this->assertStringContainsString('€100.00', $html);
        $this->assertStringContainsString('2 Nov 2026', $html);
        $this->assertStringContainsString('/infravo/document-approvals/'.$document->id, $html);
        $this->assertStringNotContainsString('fonts.googleapis.com', $html);
        $this->assertSame('Open document', $notification->toDatabase($approver)['actions'][0]['label']);
    }
}
