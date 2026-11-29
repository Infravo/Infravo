<?php

namespace Tests\Feature;

use App\Models\BudgetLine;
use App\Models\JobTitle;
use App\Models\ProcurementRequest;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\ProcurementNotification;
use App\ProcurementStatus as S;
use Database\Seeders\ProcurementPermissionsSeeder;
use Database\Seeders\SupportPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProcurementWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'procurement_requester'): User
    {
        $this->seed([ProcurementPermissionsSeeder::class, SupportPermissionsSeeder::class]);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));
        if ($role === 'support_approver') {
            $user->forceFill(['job_title_id' => JobTitle::factory()->withApprovalLimit('10000')->create()->id])->saveForAdministration(User::role('super_admin')->firstOrFail());
        }

        return $user;
    }

    private function it(): User
    {
        $user = $this->user('procurement_it');
        foreach (['ViewAny:Budget', 'View:Budget', 'ViewAny:BudgetLine', 'View:BudgetLine', 'ViewAny:Asset', 'View:Asset', 'ViewAny:Contract', 'View:Contract'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    private function item(string $price = '500', string $category = 'service'): array
    {
        return ['category' => $category, 'description' => 'IT-Bedarf', 'quantity' => '1', 'unit_price_eur' => $price, 'vendor_name' => 'Anbieter'];
    }

    private function approveOrder(ProcurementRequest $request): void
    {
        $leader = $this->user('support_approver');
        $request->requestOrderApproval($request->requester, ['approver_id' => $leader->id], $request->revision);
        $request->decideOrderApproval($leader, true, null, $request->revision);
    }

    private function reviewed(string $price = '500'): array
    {
        $employee = $this->user();
        $it = $this->it();
        $request = ProcurementRequest::open($employee, ['title' => 'Beschaffung'], [$this->item($price)]);
        $this->approveOrder($request);
        DB::table('procurement_requests')->where('id', $request->id)->update(['approval_policy_version' => 1]);
        $request->refresh();
        $request->transitionTo(S::Submitted, $employee);
        $request->transitionTo(S::InReview, $it);
        $request->account($it, ['budget_line_id' => BudgetLine::factory()->create()->id, 'cost_center' => 'IT'], [], $request->revision);

        return [$request, $employee, $it];
    }

    #[DataProvider('thresholds')]
    public function test_legacy_threshold_is_calculated_in_cents_and_cannot_be_bypassed(string $price, bool $needsManagement): void
    {
        Notification::fake();
        Queue::fake();
        [$request, $employee, $it] = $this->reviewed($price);
        $this->assertSame($needsManagement, $request->requiresManagementApproval());
        $request->transitionTo($needsManagement ? S::PendingApproval : S::Approved, $it);
        $this->assertSame($needsManagement ? S::PendingApproval : S::Approved, $request->status);
        $this->assertSame(50000, $request->approval_threshold_cents);
        $this->assertSame($request->total_cents, $request->statusLogs()->first()->meta['total_cents']);
        Queue::assertNothingPushed();
    }

    public static function thresholds(): array
    {
        return ['below' => ['499.99', false], 'equal' => ['500.00', false], 'above' => ['500.01', true]];
    }

    public function test_it_cannot_approve_above_threshold_and_management_cannot_approve_its_own_request(): void
    {
        Notification::fake();
        [$request, $employee, $it] = $this->reviewed('500.01');
        try {
            $request->transitionTo(S::Approved, $it);
            $this->fail('Threshold bypassed');
        } catch (ValidationException) {
        }
        $this->assertSame(S::InReview, $request->fresh()->status);
        $request->transitionTo(S::PendingApproval, $it);
        $employee->assignRole('procurement_management');
        $this->assertFalse($employee->can('transition', [$request, S::Approved]));
        $it->assignRole('procurement_management');
        $this->assertFalse($it->can('transition', [$request, S::Approved]));
        $manager = $this->user('procurement_management');
        foreach (['ViewAny:Budget', 'View:Budget', 'ViewAny:BudgetLine', 'View:BudgetLine'] as $permission) {
            $manager->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $request->transitionTo(S::Approved, $manager);
        $this->assertSame($manager->id, $request->statusLogs()->first()->user_id);
    }

    public function test_direct_status_and_item_changes_and_status_log_changes_are_rejected(): void
    {
        $employee = $this->user();
        $request = ProcurementRequest::open($employee, ['title' => 'Antrag', 'status' => 'approved', 'total_cents' => 1], [$this->item()]);
        $this->assertSame(S::Draft, $request->status);
        $this->assertSame(50000, $request->total_cents);
        foreach ([$request->forceFill(['status' => S::Approved]), $request->items()->first()->forceFill(['unit_price_cents' => 1])] as $model) {
            try {
                $model->save();
                $this->fail('Protected record changed');
            } catch (ValidationException) {
            }
        }
        $request->refresh();
        $this->approveOrder($request);
        $request->transitionTo(S::Submitted, $employee);
        $log = $request->statusLogs()->first();
        try {
            $log->forceFill(['comment' => 'forged'])->save();
            $this->fail('Log changed');
        } catch (ValidationException) {
        }
        $this->assertNull($log->fresh()->comment);
    }

    public function test_changes_request_unlocks_details_and_stale_edits_or_decisions_fail(): void
    {
        [$request, $employee, $it] = $this->reviewed();
        $stale = $request->fresh();
        $request->transitionTo(S::ChangesRequested, $it, 'Bitte Angebot ergänzen.');
        try {
            $stale->transitionTo(S::Approved, $it);
            $this->fail('Stale decision accepted');
        } catch (ValidationException) {
        }
        $request->revise($employee, ['title' => 'Aktualisiert'], [$this->item('600')], $request->revision);
        $this->approveOrder($request);
        $request->transitionTo(S::Submitted, $employee);
        try {
            $request->revise($employee, ['title' => 'Späte Änderung'], [$this->item()], $request->revision);
            $this->fail('Locked edit accepted');
        } catch (AuthorizationException) {
        }
        $this->assertSame('Aktualisiert', $request->fresh()->title);
        $this->assertSame(60000, $request->total_cents);
    }

    public function test_hardware_requires_current_leader_approval_of_the_actual_procurement_details(): void
    {
        Notification::fake();
        $leader = $this->user('support_approver');
        $employee = $this->user();
        $employee->assignRole('support_user');
        $employee->support_approver_id = $leader->id;
        $employee->save();
        $ticket = SupportTicket::factory()->hardware()->for($employee, 'requester')->create();
        $ticket->decideApproval($leader, true);
        $request = ProcurementRequest::open($employee, ['title' => 'Notebook', 'support_ticket_id' => $ticket->id], [$this->item('400', 'hardware')]);
        $this->assertSame('pending', $ticket->fresh()->approval_status);
        try {
            $request->transitionTo(S::Submitted, $employee);
            $this->fail('Missing approval bypassed');
        } catch (ValidationException) {
        }
        $ticket->refresh()->decideApproval($leader, true);
        $request->transitionTo(S::Submitted, $employee);
        $it = $this->it();
        $request->transitionTo(S::InReview, $it);
        $request->transitionTo(S::ChangesRequested, $it, 'Anderes Modell');
        $request->revise($employee, ['title' => 'Anderes Notebook'], [$this->item('450', 'hardware')], $request->revision);
        $this->assertSame('pending', $ticket->fresh()->approval_status);
        try {
            $request->transitionTo(S::Submitted, $employee);
            $this->fail('Changed need bypassed');
        } catch (ValidationException) {
        }
        $this->assertSame(S::ChangesRequested, $request->fresh()->status);
    }

    public function test_hardware_without_approval_cannot_be_submitted_and_foreign_ticket_is_rejected_atomically(): void
    {
        $employee = $this->user();
        $foreign = SupportTicket::factory()->hardware()->create();
        foreach ([null, $foreign->id] as $ticketId) {
            try {
                $request = ProcurementRequest::open($employee, ['title' => 'Hardware', 'support_ticket_id' => $ticketId], [$this->item('400', 'accessory')]);
                $request->transitionTo(S::Submitted, $employee);
                $this->fail('Unapproved hardware created');
            } catch (ValidationException) {
            }
        }
        $this->assertDatabaseCount('procurement_requests', 1);
        $this->assertDatabaseCount('procurement_request_items', 1);
    }

    public function test_fractional_service_quantities_are_rounded_once_per_line_without_floats(): void
    {
        $request = ProcurementRequest::open($this->user(), ['title' => 'Dienstleistung'], [array_replace($this->item('0.03'), ['quantity' => '1.50']), array_replace($this->item('0.03'), ['quantity' => '1.50'])]);
        $this->assertSame(10, $request->total_cents);
        $this->assertSame(5, $request->items()->first()->line_total_cents);
    }

    public function test_commit_dispatches_notifications_and_rollback_dispatches_nothing(): void
    {
        Notification::fake();
        $employee = $this->user();
        $it = $this->it();
        $request = ProcurementRequest::open($employee, ['title' => 'Dienstleistung'], [$this->item()]);
        $this->approveOrder($request);
        Notification::fake();
        DB::beginTransaction();
        $request->transitionTo(S::Submitted, $employee);
        DB::rollBack();
        Notification::assertNothingSent();
        $request->refresh()->transitionTo(S::Submitted, $employee);
        Notification::assertSentToTimes($it, ProcurementNotification::class, 1);
        Notification::assertNotSentTo($employee, ProcurementNotification::class);
    }

    public function test_administrator_cannot_bypass_own_management_approval_or_system_statuses(): void
    {
        Notification::fake();
        [$request, $employee, $it] = $this->reviewed('600');
        $request->transitionTo(S::PendingApproval, $it);
        $employee->assignRole(Role::findOrCreate('super_admin', 'web'));
        try {
            $request->transitionTo(S::Approved, $employee);
            $this->fail('Administrator approved own request');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame(S::PendingApproval, $request->fresh()->status);
        try {
            $request->transitionTo(S::SentToSap, $employee);
            $this->fail('Administrator forged system transition');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_it_approval_requires_budget_and_cost_center_even_without_a_form(): void
    {
        $employee = $this->user();
        $it = $this->it();
        $request = ProcurementRequest::open($employee, ['title' => 'Antrag'], [$this->item()]);
        $this->approveOrder($request);
        $request->transitionTo(S::Submitted, $employee);
        $request->transitionTo(S::InReview, $it);
        $this->expectException(ValidationException::class);
        $request->transitionTo(S::Approved, $it);
    }

    public function test_reassigned_leader_must_approve_again_before_it_can_continue(): void
    {
        Notification::fake();
        $leader = $this->user('support_approver');
        $employee = $this->user();
        $employee->support_approver_id = $leader->id;
        $employee->save();
        $ticket = SupportTicket::factory()->hardware()->for($employee, 'requester')->create();
        $request = ProcurementRequest::open($employee, ['title' => 'Hardware', 'support_ticket_id' => $ticket->id], [$this->item('100', 'hardware')]);
        $ticket->refresh()->decideApproval($leader, true);
        $request->transitionTo(S::Submitted, $employee);
        $replacement = $this->user('support_approver');
        $employee->support_approver_id = $replacement->id;
        $employee->save();
        $it = $this->it();
        try {
            $request->transitionTo(S::InReview, $it);
            $this->fail('Reassigned leader bypassed');
        } catch (ValidationException) {
        }
        $ticket->refresh()->decideApproval($replacement, true);
        $request->transitionTo(S::InReview, $it);
        $this->assertSame($ticket->approval_revision, $request->support_approval_revision);
    }

    public function test_reminders_use_current_pending_round_and_are_throttled(): void
    {
        Notification::fake();
        $this->freezeTime();
        [$request, $employee, $it] = $this->reviewed('600');
        $manager = $this->user('procurement_management');
        $request->transitionTo(S::PendingApproval, $it);
        $this->artisan('procurement:remind')->assertSuccessful();
        Notification::assertSentToTimes($manager, ProcurementNotification::class, 1);
        $this->travel(3)->days();
        $this->artisan('procurement:remind')->assertSuccessful();
        $this->artisan('procurement:remind')->assertSuccessful();
        Notification::assertSentToTimes($manager, ProcurementNotification::class, 2);
        $this->assertNotNull($request->fresh()->approval_reminded_at);
    }

    public function test_factories_use_the_normal_request_workflow_and_audit_scopes_hide_foreign_changes(): void
    {
        $request = ProcurementRequest::factory()->create();
        $employee = $request->requester;
        $foreign = ProcurementRequest::factory()->create();
        $this->actingAs($employee);
        $this->assertSame(S::Draft, $request->status);
        $this->assertSame(10000, $request->total_cents);
        $this->assertTrue(Activity::where('subject_type', ProcurementRequest::class)->where('subject_id', $request->id)->exists());
        $this->assertFalse(Activity::where('subject_type', ProcurementRequest::class)->where('subject_id', $foreign->id)->exists());
    }
}
