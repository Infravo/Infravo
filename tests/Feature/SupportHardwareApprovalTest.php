<?php

namespace Tests\Feature;

use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Roles\RelationManagers\UsersRelationManager;
use App\Filament\Support\Resources\SupportApprovals\Pages\ListSupportApprovals;
use App\Filament\Support\Resources\SupportApprovals\Pages\ViewSupportApproval;
use App\Filament\Support\Resources\SupportTickets\Pages\CreateSupportTicket;
use App\Filament\Support\Resources\SupportTickets\Pages\ListSupportTickets;
use App\Filament\SupportTicketComments;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\SupportTicketNotification;
use App\SupportAccess;
use Database\Seeders\SupportPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SupportHardwareApprovalTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'support_user'): User
    {
        $this->seed(SupportPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));

        return $user;
    }

    private function employee(?User $leader = null): User
    {
        $employee = $this->user();
        if ($leader !== null) {
            $employee->support_approver_id = $leader->id;
            $employee->save();
        }

        return $employee;
    }

    private function signIn(User $user, string $panel = 'support'): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel($panel));
    }

    #[DataProvider('categories')]
    public function test_new_tickets_require_an_allowed_category_and_ignore_forged_approval_fields(string $category): void
    {
        $leader = $this->user('support_approver');
        $employee = $this->employee($leader);
        $this->signIn($employee);
        Notification::fake();

        Livewire::test(CreateSupportTicket::class)->fillForm([
            'subject' => 'Neue Anfrage', 'description' => '<p>Bitte um Unterstützung.</p>', 'category' => $category, 'priority' => 'normal',
        ])->set('data.approval_status', 'approved')->set('data.approver_id', $employee->id)
            ->set('data.approval_decided_by', $employee->id)->call('create')->assertHasNoFormErrors();

        $ticket = SupportTicket::sole();
        $this->assertSame($category, $ticket->category);
        $this->assertNull($ticket->approval_decided_by);
        $this->assertSame('new', $ticket->status);
        if ($category === 'hardware') {
            $this->assertSame('pending', $ticket->approval_status);
            $this->assertSame($leader->id, $ticket->approver_id);
            Notification::assertSentToTimes($leader, SupportTicketNotification::class, 1);
            Notification::assertNotSentTo($employee, SupportTicketNotification::class);
        } else {
            $this->assertNull($ticket->approval_status);
            Notification::assertNothingSent();
        }
    }

    public static function categories(): array
    {
        return ['technical' => ['technical'], 'software' => ['software'], 'hardware' => ['hardware'], 'access' => ['access'], 'other' => ['other']];
    }

    #[DataProvider('invalidCategories')]
    public function test_invalid_or_missing_category_does_not_create_or_notify(mixed $category): void
    {
        $this->signIn($this->user());
        Notification::fake();

        Livewire::test(CreateSupportTicket::class)->fillForm(['subject' => 'Anfrage', 'description' => '<p>Beschreibung</p>', 'category' => $category, 'priority' => 'normal'])
            ->call('create')->assertHasFormErrors(['category']);

        $this->assertDatabaseCount('support_tickets', 0);
        Notification::assertNothingSent();
    }

    public static function invalidCategories(): array
    {
        return ['missing' => [null], 'unknown' => ['unregistered']];
    }

    public function test_legacy_tickets_stay_uncategorized_and_category_filters_respect_ownership(): void
    {
        $employee = $this->employee();
        $legacy = SupportTicket::factory()->for($employee, 'requester')->uncategorized()->createQuietly();
        $software = SupportTicket::factory()->for($employee, 'requester')->create(['category' => 'software']);
        $foreign = SupportTicket::factory()->hardware()->create();
        $legacy->update(['priority' => 'high']);
        $this->signIn($employee);

        $this->get('/support/tickets/'.$legacy->id)->assertOk()->assertSee('Not assigned');
        Livewire::test(ListSupportTickets::class)->filterTable('category', 'software')->assertCanSeeTableRecords([$software])->assertCanNotSeeTableRecords([$legacy, $foreign]);
        $this->assertNull($legacy->fresh()->category);
    }

    public function test_missing_leader_leaves_hardware_pending_without_notifying_a_random_user(): void
    {
        $employee = $this->employee();
        $this->user('support_approver');
        Notification::fake();

        $ticket = SupportTicket::factory()->for($employee, 'requester')->hardware()->create();

        $this->assertSame('pending', $ticket->approval_status);
        $this->assertNull($ticket->approver_id);
        $this->assertSame('Pending – manager missing', $ticket->approvalLabel());
        Notification::assertNothingSent();
    }

    public function test_leader_reads_only_currently_assigned_hardware_requests_without_admin_or_employee_ticket_access(): void
    {
        $leader = $this->user('support_approver');
        $employee = $this->employee($leader);
        $assigned = SupportTicket::factory()->for($employee, 'requester')->hardware()->create();
        $foreign = SupportTicket::factory()->for($this->employee($this->user('support_approver')), 'requester')->hardware()->create();
        $technical = SupportTicket::factory()->for($employee, 'requester')->create();
        $this->signIn($leader);

        Livewire::test(ListSupportApprovals::class)->assertCanSeeTableRecords([$assigned])->assertCanNotSeeTableRecords([$foreign, $technical]);
        $this->get('/support/approvals/'.$assigned->id)->assertOk()->assertSee('Approve request')->assertDontSee('Send message');
        $this->get('/support/approvals/'.$foreign->id)->assertNotFound();
        $this->get('/support/approvals/'.$technical->id)->assertNotFound();
        $this->get('/support/tickets/'.$assigned->id)->assertNotFound();
        $this->get('/infravo/support-tickets')->assertForbidden();
        Livewire::test(SupportTicketComments::class, ['ticketId' => $assigned->id])->set('body', '<p>Manipuliert</p>')->call('addComment')->assertForbidden();
        $this->assertDatabaseCount('support_ticket_comments', 0);
    }

    public function test_assigned_leader_can_approve_once_with_person_time_and_requester_notification(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 17)->setTime(10, 0));
        $leader = $this->user('support_approver');
        $employee = $this->employee($leader);
        $ticket = SupportTicket::factory()->for($employee, 'requester')->hardware()->create();
        $stale = $ticket->fresh();
        Notification::fake();
        $this->signIn($leader);

        Livewire::test(ViewSupportApproval::class, ['record' => $ticket->id])->callAction('approveHardware', ['reason' => 'Im Budget vorgesehen.'])
            ->assertHasNoActionErrors()->assertSee('Approved');

        $ticket->refresh();
        $this->assertSame('approved', $ticket->approval_status);
        $this->assertSame($leader->id, $ticket->approval_decided_by);
        $this->assertSame($leader->name, $ticket->approval_decided_by_name);
        $this->assertSame('2026-10-17 10:00:00', $ticket->approval_decided_at->toDateTimeString());
        $this->assertSame('new', $ticket->status);
        Notification::assertSentToTimes($employee, SupportTicketNotification::class, 1);
        Notification::assertNotSentTo($leader, SupportTicketNotification::class);
        try {
            $stale->decideApproval($leader, false, 'Spätere Entscheidung');
            $this->fail('A second decision was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }
        $this->assertSame('approved', $ticket->fresh()->approval_status);
        Notification::assertCount(1);
        $audit = Activity::withoutGlobalScope('operations_visibility')->where('event', 'approved')->sole();
        $this->assertSame($leader->name, $audit->properties->get('decided_by_name'));
        $this->assertSame('Im Budget vorgesehen.', $audit->properties->get('reason'));
    }

    public function test_rejection_requires_reason_and_is_visible_and_escaped_for_requester(): void
    {
        $leader = $this->user('support_approver');
        $employee = $this->employee($leader);
        $ticket = SupportTicket::factory()->for($employee, 'requester')->hardware()->create();
        $this->signIn($leader);
        Notification::fake();
        $page = Livewire::test(ViewSupportApproval::class, ['record' => $ticket->id]);
        $page->callAction('rejectHardware', ['reason' => ''])->assertHasActionErrors(['reason']);
        $this->assertSame('pending', $ticket->fresh()->approval_status);
        Notification::assertNothingSent();
        $page->setActionData(['reason' => 'Budget fehlt. <script>alert(1)</script>', 'approved' => true, 'approval_status' => 'approved', 'approval_decided_by' => $employee->id])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('rejected', $ticket->fresh()->approval_status);
        $this->assertSame($leader->id, $ticket->fresh()->approval_decided_by);
        $this->signIn($employee);
        $this->get('/support/tickets/'.$ticket->id)->assertOk()->assertSee('Rejected')->assertSee($leader->name)
            ->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert(1)', false);
        Notification::assertSentTo($employee, SupportTicketNotification::class, function (SupportTicketNotification $notification) use ($employee): bool {
            $this->assertTrue($notification->afterCommit);
            $html = (string) $notification->toMail($employee)->render();
            $this->assertStringContainsString('&lt;script&gt;', $html);
            $this->assertStringNotContainsString('<script>alert(1)', $html);

            return true;
        });
        Notification::assertCount(1);
    }

    #[DataProvider('wrongDecisionRoles')]
    public function test_other_roles_and_an_unassigned_leader_cannot_decide(string $role): void
    {
        $leader = $this->user('support_approver');
        $employee = $this->employee($leader);
        $ticket = SupportTicket::factory()->for($employee, 'requester')->hardware()->create();
        $actor = $this->user($role);
        Notification::fake();

        try {
            $ticket->decideApproval($actor, true);
            $this->fail('An unauthorized decision was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame('pending', $ticket->fresh()->approval_status);
        Notification::assertNothingSent();
    }

    public static function wrongDecisionRoles(): array
    {
        return ['employee' => ['support_user'], 'support agent' => ['support_agent'], 'administrator bypass' => ['super_admin'], 'different leader' => ['support_approver']];
    }

    public function test_self_approval_is_refused_even_for_an_administrator_with_the_approver_role(): void
    {
        $user = $this->user('super_admin');
        $user->assignRole('support_approver');
        $ticket = SupportTicket::factory()->for($user, 'requester')->hardware()->create();
        DB::table('users')->where('id', $user->id)->update(['support_approver_id' => $user->id]);
        DB::table('support_tickets')->where('id', $ticket->id)->update(['approver_id' => $user->id]);
        Notification::fake();
        try {
            $ticket->refresh()->decideApproval($user, true);
            $this->fail('Self approval was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame('pending', $ticket->fresh()->approval_status);
        Notification::assertNothingSent();
    }

    public function test_revoked_approval_permission_blocks_an_open_decision(): void
    {
        $leader = $this->user('support_approver');
        $ticket = SupportTicket::factory()->for($this->employee($leader), 'requester')->hardware()->create();
        $this->signIn($leader);
        $page = Livewire::test(ViewSupportApproval::class, ['record' => $ticket->id])->mountAction('approveHardware');
        Role::findByName('support_approver', 'web')->revokePermissionTo('Approve:SupportTicket');
        $leader->unsetRelation('roles');
        Notification::fake();

        $page->callMountedAction()->assertNotFound();

        $this->assertSame('pending', $ticket->fresh()->approval_status);
        Notification::assertNothingSent();
    }

    #[DataProvider('blockedStatuses')]
    public function test_pending_or_rejected_hardware_cannot_be_processed_as_approved(string $decision, string $status): void
    {
        $leader = $this->user('support_approver');
        $ticket = SupportTicket::factory()->for($this->employee($leader), 'requester')->hardware()->create();
        if ($decision === 'rejected') {
            $ticket->decideApproval($leader, false, 'Budget fehlt');
        }
        Notification::fake();
        try {
            $ticket->update(['status' => $status]);
            $this->fail('A blocked status was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        $this->assertSame('new', $ticket->fresh()->status);
        Notification::assertNothingSent();
    }

    public static function blockedStatuses(): array
    {
        return ['pending processing' => ['pending', 'in_progress'], 'pending resolved' => ['pending', 'resolved'], 'pending closed' => ['pending', 'closed'], 'rejected processing' => ['rejected', 'in_progress'], 'rejected resolved' => ['rejected', 'resolved']];
    }

    public function test_approved_hardware_can_be_processed_and_rejected_requests_can_be_archived_explicitly(): void
    {
        $leader = $this->user('support_approver');
        $employee = $this->employee($leader);
        $approved = SupportTicket::factory()->for($employee, 'requester')->hardware()->create();
        $rejected = SupportTicket::factory()->for($employee, 'requester')->hardware()->create();
        $approved->decideApproval($leader, true);
        $rejected->decideApproval($leader, false, 'Nicht erforderlich');
        Notification::fake();

        $approved->update(['status' => 'in_progress']);
        $approved->update(['status' => 'resolved']);
        $rejected->update(['status' => 'closed']);

        $this->assertSame('resolved', $approved->fresh()->status);
        $this->assertSame('rejected', $rejected->fresh()->approval_status);
        $this->assertSame('closed', $rejected->fresh()->status);
        Notification::assertSentToTimes($employee, SupportTicketNotification::class, 3);
    }

    public function test_category_or_approval_metadata_cannot_remove_the_hardware_requirement(): void
    {
        $leader = $this->user('support_approver');
        $ticket = SupportTicket::factory()->for($this->employee($leader), 'requester')->hardware()->create();
        Notification::fake();
        try {
            $ticket->update(['category' => 'software']);
            $this->fail('Hardware was reclassified to bypass approval.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('category', $exception->errors());
        }
        try {
            $ticket->refresh()->forceFill(['approval_status' => 'approved', 'approval_decided_by' => $leader->id])->save();
            $this->fail('Direct approval metadata was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('approval_status', $exception->errors());
        }
        $this->assertSame('hardware', $ticket->fresh()->category);
        $this->assertSame('pending', $ticket->fresh()->approval_status);
        Notification::assertNothingSent();
    }

    public function test_reclassification_to_hardware_resets_processing_and_requests_approval(): void
    {
        $leader = $this->user('support_approver');
        $employee = $this->employee($leader);
        $ticket = SupportTicket::factory()->for($employee, 'requester')->create(['category' => 'software', 'status' => 'in_progress']);
        Notification::fake();

        $ticket->update(['category' => 'hardware']);

        $this->assertSame('new', $ticket->fresh()->status);
        $this->assertSame('pending', $ticket->fresh()->approval_status);
        Notification::assertSentToTimes($leader, SupportTicketNotification::class, 1);
        Notification::assertSentToTimes($employee, SupportTicketNotification::class, 1);
    }

    public function test_changed_requirements_invalidate_old_approval_and_stale_notifications(): void
    {
        $leader = $this->user('support_approver');
        $employee = $this->employee($leader);
        $ticket = SupportTicket::factory()->for($employee, 'requester')->hardware()->create();
        $oldRequest = new SupportTicketNotification($ticket->id, $ticket->number, $ticket->subject, 'Anfrage', 'Text', 'approver', 1);
        $ticket->decideApproval($leader, true, 'Genehmigt');
        $oldDecision = new SupportTicketNotification($ticket->id, $ticket->number, $ticket->subject, 'Entscheidung', 'Text', 'requester', 1);
        $ticket->update(['status' => 'in_progress']);
        Notification::fake();

        $ticket->update(['description' => '<p>Zusätzlich werden zwei Monitore benötigt.</p>']);
        $ticket->save();

        $this->assertSame('pending', $ticket->fresh()->approval_status);
        $this->assertSame(2, $ticket->fresh()->approval_revision);
        $this->assertSame('new', $ticket->fresh()->status);
        $this->assertNull($ticket->fresh()->approval_decided_at);
        $this->assertFalse($oldRequest->shouldSend($leader, 'mail'));
        $this->assertFalse($oldDecision->shouldSend($employee, 'mail'));
        Notification::assertSentToTimes($leader, SupportTicketNotification::class, 1);
        Notification::assertSentToTimes($employee, SupportTicketNotification::class, 1);
        $this->assertStringContainsString('/support/approvals/'.$ticket->id, $oldRequest->toMail($leader)->actionUrl);
    }

    public function test_open_approval_dialog_cannot_accept_changed_requirements(): void
    {
        $leader = $this->user('support_approver');
        $ticket = SupportTicket::factory()->for($this->employee($leader), 'requester')->hardware()->create();
        $this->signIn($leader);
        $page = Livewire::test(ViewSupportApproval::class, ['record' => $ticket->id])->mountAction('approveHardware');
        $ticket->update(['subject' => 'Geänderter Hardwarebedarf']);
        Notification::fake();

        $page->callMountedAction()->assertHasActionErrors(['reason']);

        $this->assertSame('pending', $ticket->fresh()->approval_status);
        Notification::assertNothingSent();
    }

    public function test_stale_ticket_update_cannot_preserve_an_approval_for_changed_requirements(): void
    {
        $leader = $this->user('support_approver');
        $ticket = SupportTicket::factory()->for($this->employee($leader), 'requester')->hardware()->create();
        $stale = $ticket->fresh();
        $description = $ticket->description;
        $ticket->decideApproval($leader, true);
        Notification::fake();
        try {
            $stale->update(['description' => '<p>Ungeprüfte neue Anforderungen</p>']);
            $this->fail('A stale update reused an approval.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        $this->assertSame($description, $ticket->fresh()->description);
        $this->assertSame('approved', $ticket->fresh()->approval_status);
        $this->assertSame(1, $ticket->fresh()->approval_revision);
        $this->assertSame($leader->id, $ticket->fresh()->approval_decided_by);
        Notification::assertNothingSent();
    }

    public function test_reviewed_revision_cannot_be_manipulated(): void
    {
        $leader = $this->user('support_approver');
        $ticket = SupportTicket::factory()->for($this->employee($leader), 'requester')->hardware()->create();
        $this->signIn($leader);
        $page = Livewire::test(ViewSupportApproval::class, ['record' => $ticket->id]);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $page->set('reviewedRevision', 999);
    }

    public function test_admin_reassignment_resets_active_approval_and_old_leader_loses_access(): void
    {
        $leader = $this->user('support_approver');
        $replacement = $this->user('support_approver');
        $employee = $this->employee($leader);
        $admin = $this->user('super_admin');
        $ticket = SupportTicket::factory()->for($employee, 'requester')->hardware()->create();
        $ticket->decideApproval($leader, true);
        Notification::fake();

        $employee->assignSupportApprover($replacement->id, $admin);
        $employee->assignSupportApprover($replacement->id, $admin);

        $ticket->refresh();
        $this->assertSame($replacement->id, $ticket->approver_id);
        $this->assertSame('pending', $ticket->approval_status);
        $this->assertSame(2, $ticket->approval_revision);
        $this->assertFalse(SupportAccess::canReviewApproval($leader, $ticket));
        $this->assertTrue(SupportAccess::canReviewApproval($replacement, $ticket));
        Notification::assertSentToTimes($replacement, SupportTicketNotification::class, 1);
        Notification::assertNotSentTo($leader, SupportTicketNotification::class);
        Notification::assertSentToTimes($employee, SupportTicketNotification::class, 1);
    }

    public function test_existing_role_users_offer_only_leader_assignment_and_admin_can_assign_missing_leader(): void
    {
        $leader = $this->user('support_approver');
        $employee = $this->employee();
        $admin = $this->user('super_admin');
        $role = Role::findByName('support_user', 'web');
        $ticket = SupportTicket::factory()->for($employee, 'requester')->hardware()->create();
        $this->signIn($admin, 'infravo');
        Notification::fake();

        $this->get('/infravo/shield/roles/'.$role->id.'/edit')->assertOk();
        Livewire::test(UsersRelationManager::class, ['ownerRecord' => $role, 'pageClass' => EditRole::class])->assertOk()
            ->assertCanSeeTableRecords([$employee])->assertActionDoesNotExist('create')->assertActionDoesNotExist('attach')
            ->callAction(TestAction::make('assignSupportApprover')->table($employee), ['support_approver_id' => $leader->id])->assertHasNoActionErrors();

        $this->assertSame($leader->id, $employee->fresh()->support_approver_id);
        $this->assertSame($leader->id, $ticket->fresh()->approver_id);
        Notification::assertSentToTimes($leader, SupportTicketNotification::class, 1);
        $this->signIn($this->user('support_agent'), 'infravo');
        Livewire::test(UsersRelationManager::class, ['ownerRecord' => $role, 'pageClass' => EditRole::class])->assertForbidden();
    }

    public function test_mapping_requires_administrator_and_refuses_unprivileged_or_self_selected_leaders(): void
    {
        $employee = $this->employee();
        $admin = $this->user('super_admin');
        $ordinary = $this->user();
        try {
            $employee->assignSupportApprover($ordinary->id, $admin);
            $this->fail('Unprivileged leader was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('support_approver_id', $exception->errors());
        }
        $admin->assignRole('support_approver');
        try {
            $employee->assignSupportApprover($admin->id, $admin);
            $this->fail('Administrator assigned themselves.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('support_approver_id', $exception->errors());
        }
        try {
            $employee->assignSupportApprover(null, $this->user('support_agent'));
            $this->fail('Support changed the approval authority.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertNull($employee->fresh()->support_approver_id);
    }

    public function test_removed_leader_role_cancels_pending_mail_and_decision_authority(): void
    {
        $leader = $this->user('support_approver');
        $ticket = SupportTicket::factory()->for($this->employee($leader), 'requester')->hardware()->create();
        $notification = new SupportTicketNotification($ticket->id, $ticket->number, $ticket->subject, 'Freigabe', 'Text', 'approver', 1);
        $this->assertTrue($notification->shouldSend($leader, 'mail'));
        $leader->removeRole('support_approver');
        Notification::fake();

        $this->assertFalse($notification->shouldSend($leader, 'mail'));
        try {
            $ticket->decideApproval($leader, true);
            $this->fail('A former leader made a decision.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame('pending', $ticket->fresh()->approval_status);
        Notification::assertNothingSent();
    }

    #[DataProvider('invalidReasons')]
    public function test_invalid_rejection_reason_does_not_decide_or_notify(mixed $reason): void
    {
        $leader = $this->user('support_approver');
        $ticket = SupportTicket::factory()->for($this->employee($leader), 'requester')->hardware()->create();
        Notification::fake();
        try {
            $ticket->decideApproval($leader, false, $reason);
            $this->fail('An invalid rejection was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }
        $this->assertSame('pending', $ticket->fresh()->approval_status);
        Notification::assertNothingSent();
    }

    public static function invalidReasons(): array
    {
        return ['missing' => [null], 'structured payload' => [['approved' => true]], 'too long' => [str_repeat('a', 2001)]];
    }

    public function test_request_and_decision_notifications_wait_for_commit_and_rollback_does_not_queue(): void
    {
        $leader = $this->user('support_approver');
        $employee = $this->employee($leader);
        config(['queue.default' => 'database']);
        $ticket = null;
        DB::transaction(function () use ($employee, &$ticket): void {
            $ticket = SupportTicket::factory()->for($employee, 'requester')->hardware()->create();
            $this->assertDatabaseCount('jobs', 0);
        });
        $this->assertDatabaseCount('jobs', 1);
        try {
            DB::transaction(function () use ($leader, $ticket): void {
                $ticket->decideApproval($leader, true);
                $this->assertDatabaseCount('jobs', 1);
                throw new \RuntimeException('Rollback decision');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('Rollback decision', $exception->getMessage());
        }
        $this->assertSame('pending', $ticket->fresh()->approval_status);
        $this->assertDatabaseCount('jobs', 1);
        DB::transaction(function () use ($leader, $ticket): void {
            $ticket->fresh()->decideApproval($leader, true);
            $this->assertDatabaseCount('jobs', 1);
        });
        $this->assertDatabaseCount('jobs', 2);
    }
}
