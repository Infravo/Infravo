<?php

namespace Tests\Feature;

use App\DomainAttachments;
use App\Filament\Support\Resources\ProcurementRequests\Pages\CreateProcurementRequest;
use App\Filament\Support\Resources\ProcurementRequests\Pages\EditProcurementRequest;
use App\Filament\Support\Resources\ProcurementRequests\Pages\ListProcurementRequests;
use App\Filament\Support\Resources\ProcurementRequests\Pages\ViewProcurementRequest;
use App\Models\JobTitle;
use App\Models\ProcurementRequest;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\ProcurementNotification;
use App\ProcurementStatus as S;
use Database\Seeders\ProcurementPermissionsSeeder;
use Database\Seeders\SupportPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProcurementAccessTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'procurement_requester'): User
    {
        $this->seed([ProcurementPermissionsSeeder::class, SupportPermissionsSeeder::class]);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));

        return $user;
    }

    private function request(User $employee, string $title = 'Neue Beschaffung'): ProcurementRequest
    {
        $leader = $this->approver();
        $request = ProcurementRequest::open($employee, ['title' => $title, 'approver_id' => $leader->id], [['category' => 'service', 'description' => 'Dienstleistung', 'quantity' => '1', 'unit_price_eur' => '100']]);
        $request->decideOrderApproval($leader, true, null, $request->revision);

        return $request;
    }

    private function approver(): User
    {
        $leader = $this->user('support_approver');
        $leader->forceFill(['job_title_id' => JobTitle::factory()->withApprovalLimit()->create()->id])->saveForAdministration(User::role('super_admin')->firstOrFail());

        return $leader;
    }

    private function signIn(User $user, string $panel = 'support'): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel($panel));
    }

    public function test_employee_creates_and_edits_only_own_draft_and_cannot_forge_workflow_fields(): void
    {
        $employee = $this->user();
        $leader = $this->approver();
        $this->signIn($employee);
        Livewire::test(CreateProcurementRequest::class)->fillForm(['title' => 'Monitorbedarf', 'priority' => 'normal', 'approver_id' => $leader->id,
            'items' => [['category' => 'service', 'description' => 'Einrichtung', 'quantity' => '2', 'unit_price_eur' => '100']]])
            ->set('data.status', 'approved')->set('data.requester_id', $this->user()->id)->call('create')->assertHasNoFormErrors();
        $request = ProcurementRequest::sole();
        $this->assertSame($employee->id, $request->requester_id);
        $this->assertSame(S::Draft, $request->status);
        $this->assertSame(20000, $request->total_cents);
        Livewire::test(EditProcurementRequest::class, ['record' => $request->id])->fillForm(['title' => 'Geänderter Bedarf'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Geänderter Bedarf', $request->fresh()->title);
    }

    public function test_foreign_records_are_absent_and_direct_urls_return_404(): void
    {
        $employee = $this->user();
        $own = $this->request($employee);
        $foreign = $this->request($this->user(), 'Vertraulich');
        $this->signIn($employee);
        Livewire::test(ListProcurementRequests::class)->assertCanSeeTableRecords([$own])->assertCanNotSeeTableRecords([$foreign]);
        $this->get('/support/procurement-requests/'.$foreign->id)->assertNotFound();
        $this->get('/support/procurement-requests/'.$foreign->id.'/edit')->assertNotFound();
        $this->assertFalse($employee->can('view', $foreign));
        $this->assertFalse($employee->can('update', $foreign));
    }

    #[DataProvider('unprivilegedRoles')]
    public function test_unprivileged_roles_cannot_read_or_review_procurement(string $role): void
    {
        $request = $this->request($this->user());
        $user = $this->user($role);
        $this->assertFalse($user->can('view', $request));
        $this->assertFalse($user->can('transition', [$request, S::InReview]));
    }

    public static function unprivilegedRoles(): array
    {
        return ['support' => ['support_user'], 'agent' => ['support_agent'], 'leader' => ['support_approver'], 'panel' => ['panel_user']];
    }

    public function test_it_and_management_read_records_but_only_it_can_take_review(): void
    {
        $employee = $this->user();
        $request = $this->request($employee);
        $request->transitionTo(S::Submitted, $employee);
        $it = $this->user('procurement_it');
        $gf = $this->user('procurement_management');
        $this->assertTrue($it->can('view', $request));
        $this->assertTrue($gf->can('view', $request));
        $this->assertTrue($it->can('transition', [$request, S::InReview]));
        $this->assertFalse($gf->can('transition', [$request, S::InReview]));
        $this->signIn($gf, 'infravo');
        $this->get('/infravo/procurement-requests/'.$request->id)->assertOk()->assertSee('Procurement request');
    }

    public function test_actual_leader_view_shows_current_positions_and_prices_without_general_procurement_access(): void
    {
        Notification::fake();
        $leader = $this->user('support_approver');
        $employee = $this->user();
        $employee->support_approver_id = $leader->id;
        $employee->save();
        $ticket = SupportTicket::factory()->hardware()->for($employee, 'requester')->create();
        $request = ProcurementRequest::open($employee, ['title' => 'Arbeitsplatz', 'support_ticket_id' => $ticket->id], [['category' => 'hardware', 'description' => 'Notebook X', 'quantity' => '2', 'unit_price_eur' => '400']]);
        $this->signIn($leader);
        $this->get('/support/approvals/'.$ticket->id)->assertOk()->assertSee('Notebook X')->assertSee('€800.00')->assertSee('2.00');
        $request->revise($employee, ['title' => 'Arbeitsplatz'], [['category' => 'hardware', 'description' => 'Notebook Y', 'quantity' => '3', 'unit_price_eur' => '400']], $request->revision);
        $this->get('/support/approvals/'.$ticket->id)->assertOk()->assertSee('Notebook Y')->assertSee('€1,200.00')->assertDontSee('Notebook X');
        $this->assertFalse($leader->can('view', $request));
        $this->get('/support/procurement-requests/'.$request->id)->assertNotFound();
    }

    public function test_private_attachments_require_owner_access_and_cannot_be_removed_after_submission(): void
    {
        Storage::fake('domain-attachments');
        $employee = $this->user();
        $request = $this->request($employee);
        $this->signIn($employee);
        $media = DomainAttachments::upload($request, UploadedFile::fake()->createWithContent('angebot.pdf', "%PDF-1.4\nFixture\n%%EOF"));
        $url = DomainAttachments::url($request, $media);
        $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $request->transitionTo(S::Submitted, $employee);
        $this->assertFalse($employee->can('deleteAttachment', $request));
        $this->signIn($this->user());
        $this->get($url)->assertForbidden();
        Storage::disk('domain-attachments')->assertExists($media->getPathRelativeToRoot());
    }

    public function test_detail_page_hides_attachment_actions_without_attachments_and_formats_quantities(): void
    {
        Storage::fake('domain-attachments');
        $employee = $this->user();
        $request = $this->request($employee);
        $this->signIn($employee);
        $page = Livewire::test(ViewProcurementRequest::class, ['record' => $request->id])
            ->assertActionVisible('submit')->assertActionVisible('cancel')->assertActionVisible('uploadAttachment')
            ->assertActionHidden('downloadAttachment')->assertActionHidden('deleteAttachment')
            ->assertSee('More actions')->assertSeeInOrder(['Total net', 'Status', 'Order approval', 'Delivery', 'Designation', 'Quantity', 'Net total', 'Service', '€100.00', 'Procurement request', 'Approval'])->assertDontSee('1.00')->assertDontSee('— ·');

        $page->mountAction(TestAction::make('uploadAttachment')->schemaComponent('attachmentsSection', 'infolist'))
            ->fillForm(['file' => UploadedFile::fake()->createWithContent('angebot.pdf', "%PDF-1.4\nFixture\n%%EOF")])->callMountedAction()
            ->assertHasNoFormErrors()->assertSee('angebot.pdf')
            ->assertActionVisible('downloadAttachment')->assertActionVisible('deleteAttachment');
    }

    public function test_stale_mounted_action_cannot_approve_or_edit_a_new_revision(): void
    {
        $employee = $this->user();
        $request = $this->request($employee);
        $this->signIn($employee);
        $page = Livewire::test(ViewProcurementRequest::class, ['record' => $request->id]);
        $request->revise($employee, ['title' => 'Aktueller Stand'], [['category' => 'service', 'description' => 'Neu', 'quantity' => '1', 'unit_price_eur' => '200']], $request->revision);
        $page->callAction(TestAction::make('submit'))->assertHasActionErrors(['comment']);
        $this->assertSame(S::Draft, $request->fresh()->status);
    }

    public function test_notifications_escape_user_text_and_stop_after_read_permission_is_revoked(): void
    {
        $employee = $this->user();
        $request = $this->request($employee, '<script>alert(1)</script>');
        $notification = new ProcurementNotification($request->id, $request->revision, $request->number, $request->title, 'Prüfung');
        $html = (string) $notification->toMail($employee)->render();
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertTrue($notification->shouldSend($employee, 'mail'));
        $employee->removeRole('procurement_requester');
        $this->assertFalse($notification->shouldSend($employee, 'mail'));
    }

    public function test_missing_ticket_and_direct_approver_shows_a_field_error_and_creates_no_request(): void
    {
        $this->signIn($this->user());
        Livewire::test(CreateProcurementRequest::class)->fillForm(['title' => 'Hardware', 'priority' => 'normal',
            'items' => [['category' => 'hardware', 'description' => 'Notebook', 'quantity' => '1', 'unit_price_eur' => '400']]])
            ->call('create')->assertHasFormErrors(['approver_id']);
        $this->assertDatabaseCount('procurement_requests', 0);
    }

    public function test_status_decisions_are_available_in_a_read_only_drawer_for_the_record_owner(): void
    {
        $employee = $this->user();
        $request = $this->request($employee);
        $request->transitionTo(S::Submitted, $employee, 'Bitte prüfen.');
        $this->signIn($employee);
        Livewire::test(ViewProcurementRequest::class, ['record' => $request->id])->mountAction('statusHistory')
            ->assertMountedActionModalSee(['Status and decision history', 'Bitte prüfen.', $employee->name]);
    }
}
