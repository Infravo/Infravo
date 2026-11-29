<?php

namespace Tests\Feature;

use App\Filament\Resources\ProcurementRequests\Pages\CreateProcurementRequest;
use App\Filament\Resources\ProcurementRequests\Pages\EditProcurementRequest;
use App\Filament\Resources\ProcurementRequests\Pages\ListProcurementRequests;
use App\Filament\Resources\ProcurementRequests\Pages\ViewProcurementRequest;
use App\Filament\Resources\SupportTickets\Pages\CreateSupportTicket;
use App\Filament\Resources\SupportTickets\Pages\ListSupportTickets;
use App\Models\BudgetLine;
use App\Models\JobTitle;
use App\Models\ProcurementRequest;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\ProcurementNotification;
use App\Notifications\SupportTicketNotification;
use App\ProcurementStatus;
use Database\Seeders\ProcurementPermissionsSeeder;
use Database\Seeders\SupportPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class InfravoCreationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        $this->seed([SupportPermissionsSeeder::class, ProcurementPermissionsSeeder::class]);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));

        return $user;
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function requestData(string $category = 'service'): array
    {
        return ['title' => 'Arbeitsplatz einrichten', 'priority' => 'normal', 'items' => [
            ['category' => $category, 'description' => 'Arbeitsplatzausstattung', 'quantity' => '2', 'unit_price_eur' => '299.99'],
        ]];
    }

    #[DataProvider('creationPages')]
    public function test_creator_with_explicit_permission_has_a_list_action_and_create_route(string $role, string $url, string $list, string $label): void
    {
        $this->signIn($this->user($role));

        $this->get($url)->assertOk();
        Livewire::test($list)->assertActionVisible('create')->assertActionHasUrl('create', url($url))->assertSee($label);
    }

    public static function creationPages(): array
    {
        return [
            'support agent' => ['support_agent', '/infravo/support-tickets/create', ListSupportTickets::class, 'Create ticket'],
            'procurement IT' => ['procurement_it', '/infravo/procurement-requests/create', ListProcurementRequests::class, 'Request procurement'],
        ];
    }

    #[DataProvider('deniedRoles')]
    public function test_roles_without_the_module_creation_permission_receive_403(string $role, string $url): void
    {
        $this->signIn($this->user($role));

        $this->get($url)->assertForbidden();
        $this->assertDatabaseCount('support_tickets', 0);
        $this->assertDatabaseCount('procurement_requests', 0);
    }

    public static function deniedRoles(): array
    {
        return [
            'employee support' => ['support_user', '/infravo/support-tickets/create'],
            'employee procurement' => ['procurement_requester', '/infravo/procurement-requests/create'],
            'panel support' => ['panel_user', '/infravo/support-tickets/create'],
            'panel procurement' => ['panel_user', '/infravo/procurement-requests/create'],
            'IT cannot create tickets' => ['procurement_it', '/infravo/support-tickets/create'],
            'support cannot create procurement' => ['support_agent', '/infravo/procurement-requests/create'],
            'management cannot create procurement' => ['procurement_management', '/infravo/procurement-requests/create'],
            'leader cannot create support' => ['support_approver', '/infravo/support-tickets/create'],
        ];
    }

    #[DataProvider('revokedPermissions')]
    public function test_revoking_create_permission_hides_the_action_and_refuses_an_already_open_form(string $role, string $permission, string $page, string $list, string $url): void
    {
        $user = $this->user($role);
        $this->signIn($user);
        $form = Livewire::test($page);
        Role::findByName($role, 'web')->revokePermissionTo($permission);
        $user->unsetRelation('roles');

        Livewire::test($list)->assertActionHidden('create');
        $this->get($url)->assertForbidden();
        $form->call('create')->assertForbidden();
        $this->assertDatabaseCount('support_tickets', 0);
        $this->assertDatabaseCount('procurement_requests', 0);
    }

    public static function revokedPermissions(): array
    {
        return [
            'support' => ['support_agent', 'Create:SupportTicket', CreateSupportTicket::class, ListSupportTickets::class, '/infravo/support-tickets/create'],
            'procurement' => ['procurement_it', 'Create:ProcurementRequest', CreateProcurementRequest::class, ListProcurementRequests::class, '/infravo/procurement-requests/create'],
        ];
    }

    public function test_agent_ticket_creation_binds_requester_and_ignores_status_assignment_and_approval_fields(): void
    {
        $agent = $this->user('support_agent');
        $foreign = $this->user('support_user');
        $this->signIn($agent);
        Notification::fake();

        Livewire::test(CreateSupportTicket::class)->fillForm([
            'subject' => 'Notebook für meinen Arbeitsplatz', 'description' => '<p>Zusätzlicher mobiler Arbeitsplatz.</p>', 'category' => 'hardware', 'priority' => 'high',
        ])->set('data.requester_id', $foreign->id)->set('data.created_by_id', $foreign->id)->set('data.status', 'resolved')
            ->set('data.assignee_id', $agent->id)->set('data.approval_status', 'approved')->set('data.approval_decided_by', $agent->id)
            ->set('data.approver_id', $agent->id)->call('create')->assertHasNoFormErrors()
            ->assertRedirect('/infravo/support-tickets/'.SupportTicket::sole()->id);

        $ticket = SupportTicket::sole();
        $this->assertSame($agent->id, $ticket->requester_id);
        $this->assertSame('new', $ticket->status);
        $this->assertSame('pending', $ticket->approval_status);
        $this->assertNull($ticket->approver_id);
        $this->assertNull($ticket->approval_decided_by);
        $this->assertNull($ticket->assignee_id);
        $this->get('/infravo/support-tickets/'.$ticket->id)->assertOk()->assertSee('Pending – manager missing');
        $this->assertFalse($agent->canAccessPanel(Filament::getPanel('support')));
        Notification::assertNothingSent();
    }

    public function test_native_ticket_form_keeps_category_required_and_rich_text_validation(): void
    {
        $this->signIn($this->user('support_agent'));

        Livewire::test(CreateSupportTicket::class)->fillForm(['subject' => 'Issue', 'description' => '<p>Beschreibung</p>'])->call('create')->assertHasFormErrors(['category']);
        Livewire::test(CreateSupportTicket::class)->fillForm(['subject' => 'Issue', 'category' => 'technical', 'description' => '<p><br></p>'])->call('create')->assertHasFormErrors(['description']);
        $this->assertDatabaseCount('support_tickets', 0);
    }

    public function test_hardware_created_by_an_agent_requires_the_assigned_leader_and_has_accessible_notifications(): void
    {
        $agent = $this->user('support_agent');
        $leader = $this->user('support_approver');
        $agent->support_approver_id = $leader->id;
        $agent->save();
        $this->signIn($agent);
        Notification::fake();
        Livewire::test(CreateSupportTicket::class)->fillForm(['subject' => 'Hardwarebedarf', 'description' => '<p>Notebook.</p>', 'category' => 'hardware', 'priority' => 'normal'])->call('create')->assertHasNoFormErrors();
        $ticket = SupportTicket::sole();
        Notification::assertSentToTimes($leader, SupportTicketNotification::class, 1);
        Notification::assertNotSentTo($agent, SupportTicketNotification::class);
        try {
            $ticket->update(['status' => 'in_progress']);
            $this->fail('Agent bypassed hardware approval.');
        } catch (ValidationException) {
        }
        $this->actingAs($leader);
        $ticket->refresh()->decideApproval($leader, true);
        Notification::assertSentTo($agent, SupportTicketNotification::class, function (SupportTicketNotification $notification) use ($agent, $ticket): bool {
            return $notification->shouldSend($agent, 'mail') && str_ends_with($notification->toMail($agent)->actionUrl, '/infravo/support-tickets/'.$ticket->id);
        });
        $this->assertSame('approved', $ticket->fresh()->approval_status);
    }

    public function test_procurement_creation_uses_the_workflow_and_self_identity_despite_forged_fields(): void
    {
        $it = $this->user('procurement_it');
        $foreign = $this->user('procurement_requester');
        $leader = $this->user('support_approver');
        $leader->forceFill(['job_title_id' => JobTitle::factory()->withApprovalLimit()->create()->id])->saveForAdministration(User::role('super_admin')->firstOrFail());
        $this->signIn($it);

        Livewire::test(CreateProcurementRequest::class)->fillForm($this->requestData() + ['approver_id' => $leader->id])
            ->set('data.requester_id', $foreign->id)->set('data.created_by_id', $foreign->id)->set('data.status', 'approved')
            ->set('data.total_cents', 1)->set('data.approved_at', now()->toDateTimeString())
            ->call('create')->assertHasNoFormErrors()->assertRedirect('/infravo/procurement-requests/'.ProcurementRequest::sole()->id);

        $request = ProcurementRequest::sole();
        $this->assertSame($it->id, $request->requester_id);
        $this->assertSame($it->id, $request->created_by_id);
        $this->assertSame(59998, $request->total_cents);
        $this->assertSame(ProcurementStatus::Draft, $request->status);
        $this->assertNull($request->approved_at);
        $this->assertFalse($it->canAccessPanel(Filament::getPanel('support')));
        $this->get('/infravo/procurement-requests/'.$request->id)->assertOk();
        $notification = new ProcurementNotification($request->id, $request->revision, $request->number, $request->title, 'Rückfrage');
        $this->assertTrue($notification->shouldSend($it, 'mail'));
        $this->assertStringEndsWith('/infravo/procurement-requests/'.$request->id, $notification->toMail($it)->actionUrl);
    }

    public function test_admin_hardware_procurement_requires_an_own_ticket_and_concrete_leader_approval(): void
    {
        Notification::fake();
        $it = $this->user('procurement_it');
        $it->assignRole('support_agent');
        $foreign = SupportTicket::factory()->hardware()->create();
        $own = SupportTicket::factory()->hardware()->for($it, 'requester')->create();
        $this->signIn($it);
        Livewire::test(CreateProcurementRequest::class)->fillForm($this->requestData('hardware'))->call('create')->assertHasFormErrors(['approver_id']);
        Livewire::test(CreateProcurementRequest::class)->fillForm($this->requestData('hardware') + ['support_ticket_id' => $foreign->id])->call('create')->assertHasFormErrors(['support_ticket_id']);
        $this->assertDatabaseCount('procurement_requests', 0);
        Livewire::test(CreateProcurementRequest::class)->fillForm($this->requestData('hardware') + ['support_ticket_id' => $own->id])->call('create')->assertHasNoFormErrors();
        $request = ProcurementRequest::sole();
        Livewire::test(ViewProcurementRequest::class, ['record' => $request->id])->callAction('submit')->assertHasActionErrors(['comment']);
        $this->assertSame(ProcurementStatus::Draft, $request->fresh()->status);
        $this->assertSame('pending', $own->fresh()->approval_status);
        Notification::assertNothingSent();
    }

    public function test_it_draft_requires_another_order_approver_and_budget_before_it_release(): void
    {
        $it = $this->user('procurement_it');
        $it->assignRole('procurement_management');
        foreach (['ViewAny:Budget', 'View:Budget', 'ViewAny:BudgetLine', 'View:BudgetLine'] as $permission) {
            $it->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $line = BudgetLine::factory()->create();
        $leader = $this->user('support_approver');
        $leader->forceFill(['job_title_id' => JobTitle::factory()->withApprovalLimit()->create()->id])->saveForAdministration(User::role('super_admin')->firstOrFail());
        $this->signIn($it);
        Livewire::test(CreateProcurementRequest::class)->fillForm($this->requestData() + ['approver_id' => $leader->id])->call('create')->assertHasNoFormErrors();
        $request = ProcurementRequest::sole();
        Livewire::test(EditProcurementRequest::class, ['record' => $request->id])->fillForm(['title' => 'Geprüfter Bedarf'])->call('save')->assertHasNoFormErrors();
        $request->refresh()->decideOrderApproval($leader, true, null, $request->fresh()->revision);
        $request->transitionTo(ProcurementStatus::Submitted, $it);
        $this->get('/infravo/procurement-requests/'.$request->id.'/edit')->assertForbidden();
        $request->transitionTo(ProcurementStatus::InReview, $it);
        try {
            $request->transitionTo(ProcurementStatus::Approved, $it);
            $this->fail('Missing accounting was bypassed.');
        } catch (ValidationException) {
        }
        $request->account($it, ['budget_line_id' => $line->id, 'cost_center' => 'IT'], [], $request->revision);
        $request->transitionTo(ProcurementStatus::Approved, $it);
        $this->assertSame(ProcurementStatus::Approved, $request->status);
        $this->assertSame($leader->id, $request->approval_decided_by);
        $this->assertSame('Geprüfter Bedarf', $request->fresh()->title);
    }

    public function test_targeted_seed_updates_existing_creator_roles_without_restoring_other_permissions_or_assigning_accounts(): void
    {
        $this->seed([SupportPermissionsSeeder::class, ProcurementPermissionsSeeder::class]);
        $support = Role::findByName('support_agent', 'web');
        $it = Role::findByName('procurement_it', 'web');
        $support->revokePermissionTo(['Create:SupportTicket', 'Update:SupportTicket']);
        $it->revokePermissionTo(['Create:ProcurementRequest', 'Review:ProcurementRequest']);

        $this->seed([SupportPermissionsSeeder::class, ProcurementPermissionsSeeder::class]);

        $this->assertTrue($support->fresh()->hasPermissionTo('Create:SupportTicket'));
        $this->assertFalse($support->fresh()->hasPermissionTo('Update:SupportTicket'));
        $this->assertTrue($it->fresh()->hasPermissionTo('Create:ProcurementRequest'));
        $this->assertFalse($it->fresh()->hasPermissionTo('Review:ProcurementRequest'));
        $this->assertDatabaseCount('users', 0);
    }
}
