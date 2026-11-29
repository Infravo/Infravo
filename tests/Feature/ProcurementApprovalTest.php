<?php

namespace Tests\Feature;

use App\Filament\Resources\ProcurementRequests\Pages\CreateProcurementRequest;
use App\Filament\Support\Resources\ProcurementRequests\Pages\ViewProcurementRequest;
use App\Jobs\SendProcurementToSap;
use App\Models\BudgetLine;
use App\Models\JobTitle;
use App\Models\ProcurementRequest;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\ProcurementNotification;
use App\Notifications\SupportTicketNotification;
use App\ProcurementStatus as S;
use App\Services\Sap\PurchaseRequestService;
use Database\Seeders\ProcurementPermissionsSeeder;
use Database\Seeders\SupportPermissionsSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Packstub\Flow\Exceptions\WorkflowException;
use Packstub\Flow\Nodes\Actions\UpdateRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProcurementApprovalTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'procurement_requester'): User
    {
        $this->seed([ProcurementPermissionsSeeder::class, SupportPermissionsSeeder::class]);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));

        return $user;
    }

    private function approver(string $limit = '2500.00'): User
    {
        $title = JobTitle::factory()->withApprovalLimit($limit)->create();
        $user = $this->user('support_approver');
        $user->forceFill(['job_title_id' => $title->id])->saveForAdministration(User::role('super_admin')->firstOrFail());

        return $user->fresh();
    }

    private function items(string $price = '2500.00'): array
    {
        return [['category' => 'hardware', 'description' => 'Notebook', 'quantity' => '1', 'unit_price_eur' => $price]];
    }

    private function order(string $price = '2500.00'): array
    {
        $requester = $this->user();
        $approver = $this->approver();
        $request = ProcurementRequest::open($requester, ['title' => 'Notebook', 'approver_id' => $approver->id], $this->items($price));

        return [$request, $requester, $approver];
    }

    public function test_direct_approval_at_job_title_limit_replaces_fixed_500_euro_stage(): void
    {
        Notification::fake();
        [$request, $requester, $approver] = $this->order();
        $it = $this->user('procurement_it');
        foreach (['View:BudgetLine', 'ViewAny:BudgetLine', 'View:Budget', 'ViewAny:Budget'] as $permission) {
            $it->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $line = BudgetLine::factory()->create();

        $request->decideOrderApproval($approver, true, 'Genehmigt', $request->revision);
        $request->transitionTo(S::Submitted, $requester);
        $request->transitionTo(S::InReview, $it);
        $request->account($it, ['budget_line_id' => $line->id, 'cost_center' => 'IT'], [], $request->revision);
        $request->transitionTo(S::Approved, $it);

        $this->assertNull($request->support_ticket_id);
        $this->assertFalse($request->requiresManagementApproval());
        $this->assertNull($request->approval_threshold_cents);
        $this->assertSame(250000, $request->approval_limit_cents);
        $this->assertSame(S::Approved, $request->status);
        $this->assertSame($approver->id, $request->approval_decided_by);
        $decision = $request->statusLogs()->where('comment', 'Order approval granted')->sole();
        $this->assertSame(250000, $decision->meta['total_cents']);
        $this->assertSame(250000, $decision->meta['approval_limit_cents']);
        Notification::assertSentTo($approver, ProcurementNotification::class);
    }

    #[DataProvider('overLimitItems')]
    public function test_limit_covers_the_entire_order_and_rejects_excess_atomically(array $items): void
    {
        Notification::fake();
        $requester = $this->user();
        $approver = $this->approver();

        try {
            ProcurementRequest::open($requester, ['title' => 'Bestellung', 'approver_id' => $approver->id], $items);
            $this->fail('Limit exceeded');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('approver_id', $exception->errors());
        }

        $this->assertDatabaseCount('procurement_requests', 0);
        $this->assertDatabaseCount('procurement_request_items', 0);
        Notification::assertNothingSent();
    }

    public static function overLimitItems(): array
    {
        return [
            'one cent over' => [[['category' => 'hardware', 'description' => 'Notebook', 'quantity' => '1', 'unit_price_eur' => '2500.01']]],
            'sum of positions' => [[['category' => 'hardware', 'description' => 'Notebook', 'quantity' => '1', 'unit_price_eur' => '1300'],
                ['category' => 'accessory', 'description' => 'Zubehör', 'quantity' => '1', 'unit_price_eur' => '1300']]],
            'quantity' => [[['category' => 'service', 'description' => 'Dienstleistung', 'quantity' => '2', 'unit_price_eur' => '1300']]],
        ];
    }

    public function test_self_approval_wrong_role_and_zero_limit_do_not_grant_authority(): void
    {
        $requester = $this->user();
        $approver = $this->approver('0');
        $unprivileged = $this->user('panel_user');
        $unprivileged->forceFill(['job_title_id' => $this->approver()->job_title_id])->saveForAdministration(User::role('super_admin')->firstOrFail());
        foreach ([$requester, $approver, $unprivileged] as $person) {
            try {
                ProcurementRequest::open($requester, ['title' => 'Bestellung', 'approver_id' => $person->id], $this->items('10'));
                $this->fail('Unauthorized person selected');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('approver_id', $exception->errors());
            }
        }
        $this->assertDatabaseCount('procurement_requests', 0);
    }

    public function test_missing_approval_cannot_be_submitted_and_forged_decision_fields_are_ignored(): void
    {
        $requester = $this->user();
        $request = ProcurementRequest::open($requester, ['title' => 'Bestellung', 'status' => 'approved', 'approval_status' => 'approved',
            'approval_limit_cents' => 999999999, 'approval_decided_by' => $requester->id, 'approval_policy_version' => 1], $this->items('10'));
        $this->assertSame(2, $request->approval_policy_version);
        $this->assertNull($request->approval_status);

        try {
            $request->transitionTo(S::Submitted, $requester);
            $this->fail('Missing approval bypassed');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('approver_id', $exception->errors());
        }
        $this->assertSame(S::Draft, $request->fresh()->status);
    }

    public function test_position_and_recipient_changes_invalidate_decisions_and_stale_notifications(): void
    {
        Notification::fake();
        [$request, $requester, $approver] = $this->order('100');
        $replacement = $this->approver();
        $notice = new ProcurementNotification($request->id, $request->revision, $request->number, $request->title, 'Freigabe', 'approver');
        $this->assertTrue($notice->shouldSend($approver, 'mail'));
        $oldRevision = $request->revision;
        $request->revise($requester, ['approver_id' => $replacement->id], $this->items('200'), $request->revision);
        $this->assertFalse($notice->shouldSend($approver, 'mail'));

        try {
            $request->decideOrderApproval($approver, true, null, $oldRevision);
            $this->fail('Stale decision accepted');
        } catch (ValidationException) {
        }
        $request->decideOrderApproval($replacement, true, null, $request->revision);
        $request->revise($requester, [], $this->items('201'), $request->revision);
        $this->assertSame('pending', $request->approval_status);
        $this->assertNull($request->approval_decided_by);
        Notification::assertSentTo($replacement, ProcurementNotification::class);
    }

    #[DataProvider('authorityChanges')]
    public function test_current_job_title_limit_and_role_are_checked_again_before_continuing(string $change): void
    {
        Notification::fake();
        [$request, $requester, $approver] = $this->order('100');
        $request->decideOrderApproval($approver, true, null, $request->revision);
        if ($change === 'limit') {
            $approver->jobTitle->saveForAdministration(User::role('super_admin')->firstOrFail(), ['approval_limit_eur' => '50']);
        } elseif ($change === 'raised limit') {
            $approver->jobTitle->saveForAdministration(User::role('super_admin')->firstOrFail(), ['approval_limit_eur' => '3000']);
        } elseif ($change === 'title') {
            $approver->forceFill(['job_title_id' => JobTitle::factory()->withApprovalLimit()->create()->id])->saveForAdministration(User::role('super_admin')->firstOrFail());
        } elseif ($change === 'permission') {
            Role::findByName('support_approver', 'web')->revokePermissionTo('Approve:SupportTicket');
        } else {
            $approver->removeRole('support_approver');
        }

        try {
            $request->transitionTo(S::Submitted, $requester);
            $this->fail('Changed authority accepted');
        } catch (ValidationException) {
        }

        $this->assertSame(S::Draft, $request->fresh()->status);
    }

    public static function authorityChanges(): array
    {
        return ['limit' => ['limit'], 'raised limit' => ['raised limit'], 'title' => ['title'], 'role' => ['role'], 'permission' => ['permission']];
    }

    public function test_hardware_ticket_path_requires_job_title_limit_for_linked_order(): void
    {
        Notification::fake();
        $requester = $this->user();
        $requester->assignRole('support_user');
        $approver = $this->approver('100');
        $requester->forceFill(['support_approver_id' => $approver->id])->save();
        $ticket = SupportTicket::factory()->hardware()->for($requester, 'requester')->create();
        $request = ProcurementRequest::open($requester, ['title' => 'Notebook', 'support_ticket_id' => $ticket->id], $this->items('100'));
        $ticket->refresh()->decideApproval($approver, true);
        $request->transitionTo(S::Submitted, $requester);
        $this->assertSame(10000, $ticket->fresh()->approval_limit_cents);
        $approver->jobTitle->saveForAdministration(User::role('super_admin')->firstOrFail(), ['approval_limit_eur' => '99']);
        try {
            $request->ensureHardwareApproved();
            $this->fail('Ticket limit bypassed');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('support_ticket_id', $exception->errors());
        }
        Notification::assertSentTo($approver, SupportTicketNotification::class);
    }

    public function test_assigned_approver_sees_native_detail_and_decides_but_cannot_access_other_orders(): void
    {
        Notification::fake();
        [$request, $requester, $approver] = $this->order('100');
        $foreign = ProcurementRequest::open($requester, ['title' => 'Andere Bestellung'], $this->items('20'));
        $this->actingAs($approver);
        Filament::setCurrentPanel(Filament::getPanel('support'));

        $this->get('/support/procurement-requests/'.$request->id)->assertOk()->assertSee('Approve order');
        $this->get('/support/procurement-requests/'.$foreign->id)->assertNotFound();
        Livewire::test(ViewProcurementRequest::class, ['record' => $request->id])
            ->callAction('approveOrder', ['reason' => 'Passt'])->assertHasNoActionErrors();

        $this->assertSame('approved', $request->fresh()->approval_status);
        Notification::assertSentTo($requester, ProcurementNotification::class);
    }

    public function test_rich_approver_options_recheck_amount_limits_and_keep_names_escaped_and_ids_scalar(): void
    {
        Notification::fake();
        $it = $this->user('procurement_it');
        $low = $this->approver('100');
        $high = $this->approver('1000');
        $high->forceFill(['name' => '<img src=x onerror=alert(1)>'])->saveForAdministration(User::role('super_admin')->firstOrFail());
        $ordinary = User::factory()->create();
        $this->actingAs($it);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $page = Livewire::test(CreateProcurementRequest::class)->fillForm([
            'title' => 'Auswahl nach Nettolimit', 'priority' => 'normal', 'items' => $this->items('50'), 'approver_id' => $high->id,
        ])->assertDontSee('<img src=x onerror=alert(1)>', false);
        $field = $page->instance()->getSchema('form')->getComponent(fn (mixed $component): bool => $component instanceof Select && $component->getName() === 'approver_id');
        $options = $field->getOptions();
        $this->assertArrayHasKey($low->id, $options);
        $this->assertArrayHasKey($high->id, $options);
        $this->assertArrayNotHasKey($ordinary->id, $options);
        $this->assertStringContainsString('€1,000.00', $options[$high->id]);

        $page->fillForm(['items' => $this->items('150'), 'approver_id' => $low->id])->call('create')->assertHasFormErrors(['approver_id']);

        $this->assertDatabaseCount('procurement_requests', 0);
        Notification::assertNothingSent();
        $page->fillForm(['approver_id' => (string) $high->id])->call('create')->assertHasNoFormErrors();
        $request = ProcurementRequest::sole();
        $this->assertSame($high->id, $request->approver_id);
        $this->assertSame(15000, $request->total_cents);
        Notification::assertSentTo($high, ProcurementNotification::class);
    }

    public function test_native_infravo_form_creates_hardware_without_ticket_using_direct_approver(): void
    {
        Notification::fake();
        $it = $this->user('procurement_it');
        $approver = $this->approver();
        $this->actingAs($it);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        Livewire::test(CreateProcurementRequest::class)->fillForm(['title' => 'Hardware ohne Ticket', 'priority' => 'normal',
            'approver_id' => $approver->id, 'items' => $this->items('100')])->call('create')->assertHasNoFormErrors();

        $request = ProcurementRequest::sole();
        $this->assertSame($approver->id, $request->approver_id);
        $this->assertNull($request->support_ticket_id);
        $this->assertSame('pending', $request->approval_status);
        Notification::assertSentTo($approver, ProcurementNotification::class);
    }

    public function test_legacy_approval_cannot_silently_authorize_a_new_order_and_can_be_renewed(): void
    {
        Notification::fake();
        [$request, $requester, $approver] = $this->order('100');
        DB::table('procurement_requests')->where('id', $request->id)->update(['approval_policy_version' => 1, 'status' => 'approved', 'approver_id' => null]);
        $request->refresh();
        try {
            $request->ensureHardwareApproved();
            $this->fail('Legacy approval adopted');
        } catch (ValidationException) {
        }

        $request->requestOrderApproval($requester, ['approver_id' => $approver->id], $request->revision);
        $this->assertSame(2, $request->approval_policy_version);
        $this->assertSame(S::Approved, $request->status);
        $this->assertFalse($request->status->isEditable());
        $this->assertNull($request->approved_at);
        $this->assertSame('pending', $request->approval_status);
        Notification::assertSentTo($approver, ProcurementNotification::class);
    }

    public function test_delayed_sap_job_rechecks_current_authority_before_any_sap_call(): void
    {
        Notification::fake();
        Http::preventStrayRequests();
        [$request, $requester, $approver] = $this->order('100');
        $request->decideOrderApproval($approver, true, null, $request->revision);
        DB::table('procurement_requests')->where('id', $request->id)->update(['status' => 'approved']);
        $approver->jobTitle->saveForAdministration(User::role('super_admin')->firstOrFail(), ['approval_limit_eur' => '99']);
        config(['procurement.sap.enabled' => true, 'procurement.sap.base_url' => 'https://sap.invalid/b1s/v2', 'procurement.sap.company_db' => 'TEST', 'procurement.sap.username' => 'fixture', 'procurement.sap.password' => 'fixture']);
        Notification::fake();
        $service = $this->mock(PurchaseRequestService::class);
        $service->shouldNotReceive('findExisting');
        $service->shouldNotReceive('create');

        (new SendProcurementToSap($request->id))->handle($service);

        $this->assertSame(S::SapError, $request->fresh()->status);
        Http::assertNothingSent();
        Notification::assertNotSentTo($approver, ProcurementNotification::class);
    }

    public function test_approver_with_correct_role_and_limit_cannot_approve_own_order_even_as_administrator(): void
    {
        $requester = $this->approver();
        $requester->assignRole(['procurement_requester', Role::findOrCreate('super_admin', 'web')]);

        try {
            ProcurementRequest::open($requester, ['title' => 'Eigene Bestellung', 'approver_id' => $requester->id], $this->items('100'));
            $this->fail('Administrator authorized own order');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('approver_id', $exception->errors());
        }

        $this->assertDatabaseCount('procurement_requests', 0);
    }

    public function test_wrong_person_and_forged_approval_route_cannot_decide_or_save_an_order(): void
    {
        Notification::fake();
        [$request, $requester, $approver] = $this->order('100');
        $other = $this->approver();
        try {
            $request->decideOrderApproval($other, true, null, $request->revision);
            $this->fail('Unassigned approver decided');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $ticket = SupportTicket::factory()->hardware()->for($requester, 'requester')->create();
        try {
            ProcurementRequest::open($requester, ['title' => 'Beide Wege', 'support_ticket_id' => $ticket->id, 'approver_id' => $approver->id], $this->items('100'));
            $this->fail('Ambiguous approval route accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('approver_id', $exception->errors());
        }
        $this->assertSame('pending', $request->fresh()->approval_status);
        $this->assertDatabaseCount('procurement_requests', 1);
        Notification::assertNotSentTo($other, ProcurementNotification::class);
    }

    public function test_restoring_previous_title_or_limit_still_requires_a_new_decision(): void
    {
        Notification::fake();
        [$request, $requester, $approver] = $this->order('100');
        $request->decideOrderApproval($approver, true, null, $request->revision);
        $title = $approver->jobTitle;
        $title->saveForAdministration(User::role('super_admin')->firstOrFail(), ['approval_limit_eur' => '3000']);
        $title->saveForAdministration(User::role('super_admin')->firstOrFail(), ['approval_limit_eur' => '2500']);

        try {
            $request->ensureHardwareApproved();
            $this->fail('Old approval became valid again');
        } catch (ValidationException) {
        }
        $request->requestOrderApproval($requester, ['approver_id' => $approver->id], $request->revision);
        $request->decideOrderApproval($approver, true, null, $request->revision);
        $request->ensureHardwareApproved();
        $this->assertSame(3, $request->approval_job_title_revision);
        Notification::assertSentTo($approver, ProcurementNotification::class);
    }

    public function test_rejection_needs_reason_and_does_not_allow_submission(): void
    {
        Notification::fake();
        [$request, $requester, $approver] = $this->order('100');
        try {
            $request->decideOrderApproval($approver, false, null, $request->revision);
            $this->fail('Rejection without reason accepted');
        } catch (ValidationException $exception) {
            $this->assertSame(['Please give a reason for the rejection.'], $exception->errors()['reason']);
        }
        $request->decideOrderApproval($approver, false, 'Zu teuer', $request->revision);
        try {
            $request->transitionTo(S::Submitted, $requester);
            $this->fail('Rejected order submitted');
        } catch (ValidationException) {
        }
        $this->assertSame('rejected', $request->fresh()->approval_status);
        $this->assertSame('Zu teuer', $request->approval_reason);
        Notification::assertSentTo($requester, ProcurementNotification::class);
    }

    public function test_direct_approval_reminder_is_throttled_and_does_not_notify_revoked_approvers(): void
    {
        Notification::fake();
        $this->freezeTime();
        [$request, $requester, $approver] = $this->order('100');
        $this->travel(3)->days();
        $this->artisan('procurement:remind')->assertSuccessful();
        $this->artisan('procurement:remind')->assertSuccessful();
        Notification::assertSentToTimes($approver, ProcurementNotification::class, 2);
        $approver->removeRole('support_approver');
        $this->travel(2)->days();
        $this->artisan('procurement:remind')->assertSuccessful();
        Notification::assertSentToTimes($approver, ProcurementNotification::class, 2);
        $this->assertNotNull($request->fresh()->approval_reminded_at);
    }

    public function test_sap_service_itself_refuses_a_draft_before_any_outbound_request(): void
    {
        Notification::fake();
        Http::preventStrayRequests();
        [$request] = $this->order('100');

        try {
            app(PurchaseRequestService::class)->create($request);
            $this->fail('SAP service bypassed workflow');
        } catch (ValidationException $exception) {
            $this->assertSame(['Only currently approved orders may be sent to SAP.'], $exception->errors()['status']);
        }

        $this->assertSame(S::Draft, $request->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_generic_silent_workflow_cannot_forge_procurement_approval_or_fingerprint(): void
    {
        Notification::fake();
        [$request] = $this->order('100');

        try {
            (new UpdateRecord)->handle(['attributes' => [
                'status' => 'approved', 'approval_status' => 'approved', 'approval_fingerprint' => 'forged',
            ], 'force' => true, 'silently' => true], ['model' => $request]);
            $this->fail('Generic workflow forged financial approval');
        } catch (ValidationException|WorkflowException) {
        }

        $this->assertSame(S::Draft, $request->fresh()->status);
        $this->assertSame('pending', $request->fresh()->approval_status);
        $this->assertNull($request->fresh()->approval_fingerprint);
        Notification::assertSentTo($request->approver, ProcurementNotification::class);
    }
}
