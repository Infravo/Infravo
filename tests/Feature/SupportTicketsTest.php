<?php

namespace Tests\Feature;

use App\Filament\Resources\SupportTickets\Pages\EditSupportTicket as EditAgentTicket;
use App\Filament\Resources\SupportTickets\Pages\ViewSupportTicket as ViewAgentTicket;
use App\Filament\Support\Resources\SupportTickets\Pages\CreateSupportTicket;
use App\Filament\Support\Resources\SupportTickets\Pages\ListSupportTickets;
use App\Filament\SupportTicketComments;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\SupportTicketNotification;
use App\Spatie5ActivitySource;
use Database\Seeders\SupportPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use LaBoiteACode\FilamentActivityTimeline\Sources\SpatieActivitySource;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SupportTicketsTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'support_user'): User
    {
        $this->seed(SupportPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));

        return $user;
    }

    private function signIn(User $user, string $panel = 'support'): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel($panel));
    }

    public function test_employee_lists_and_reads_only_own_tickets_and_cannot_open_admin_routes(): void
    {
        $employee = $this->user();
        $own = SupportTicket::factory()->for($employee, 'requester')->create();
        $other = SupportTicket::factory()->create();
        $this->signIn($employee);

        Livewire::test(ListSupportTickets::class)->assertOk()->assertCanSeeTableRecords([$own])->assertCanNotSeeTableRecords([$other]);
        $this->get('/support/tickets/'.$own->id)->assertOk()->assertSee($own->subject);
        $this->get('/support/tickets/'.$other->id)->assertNotFound();
        $this->get('/infravo/support-tickets')->assertForbidden();
        $this->get('/infravo/shield/roles')->assertForbidden();
        $this->get('/support/tickets/'.$own->id.'/edit')->assertNotFound();
    }

    public function test_create_uses_authenticated_requester_and_ignores_forged_status_assignee_and_owner(): void
    {
        $employee = $this->user();
        $impostor = $this->user('support_agent');
        $this->signIn($employee);
        Notification::fake();

        Livewire::test(CreateSupportTicket::class)->fillForm([
            'category' => 'technical', 'subject' => 'VPN funktioniert nicht', 'description' => '<p>Verbindung wird getrennt.</p>', 'priority' => 'high',
        ])->set('data.requester_id', $impostor->id)->set('data.status', 'closed')->set('data.assignee_id', $impostor->id)
            ->call('create')->assertHasNoFormErrors();

        $ticket = SupportTicket::sole();
        $this->assertSame($employee->id, $ticket->requester_id);
        $this->assertSame('new', $ticket->status);
        $this->assertSame('high', $ticket->priority);
        $this->assertNull($ticket->assignee_id);
        $this->assertSame('SUP-'.str_pad((string) $ticket->id, 6, '0', STR_PAD_LEFT), $ticket->number);
        $this->assertDatabaseCount('tasks', 0);
        Notification::assertNothingSent();
    }

    public function test_empty_description_is_rejected_without_creating_a_ticket(): void
    {
        $this->signIn($this->user());

        Livewire::test(CreateSupportTicket::class)->fillForm(['category' => 'technical', 'subject' => 'Problem', 'description' => '<p><br></p>', 'priority' => 'normal'])
            ->call('create')->assertHasFormErrors(['description']);

        $this->assertDatabaseCount('support_tickets', 0);
    }

    public function test_employee_cannot_update_or_delete_tickets_and_agent_permissions_are_explicit(): void
    {
        $employee = $this->user();
        $agent = $this->user('support_agent');
        $ticket = SupportTicket::factory()->for($employee, 'requester')->create();
        $other = SupportTicket::factory()->create();
        $this->signIn($employee);

        $this->assertTrue(Gate::allows('view', $ticket));
        $this->assertFalse(Gate::allows('view', $other));
        $this->assertFalse(Gate::allows('update', $ticket));
        $this->assertFalse(Gate::allows('delete', $ticket));
        $this->signIn($agent, 'infravo');
        $this->assertTrue(Gate::allows('update', $ticket));
        $this->assertTrue(Gate::allows('comment', $ticket));
        $this->assertFalse(Gate::allows('delete', $ticket));
        Role::findByName('support_agent', 'web')->revokePermissionTo('Update:SupportTicket');
        $agent->unsetRelation('roles');
        $this->assertFalse(Gate::allows('update', $ticket));
        $this->get('/infravo/support-tickets/'.$ticket->id.'/edit')->assertForbidden();
    }

    public function test_agent_updates_status_assignment_and_priority_and_notifies_only_requester_once(): void
    {
        $employee = $this->user();
        $agent = $this->user('support_agent');
        $ticket = SupportTicket::factory()->for($employee, 'requester')->create();
        $this->signIn($agent, 'infravo');
        Notification::fake();

        $page = Livewire::test(EditAgentTicket::class, ['record' => $ticket->id])->fillForm([
            'status' => 'in_progress', 'priority' => 'urgent', 'assignee_id' => $agent->id,
        ])->set('data.requester_id', $agent->id)->set('data.subject', 'Manipulierter Betreff')->set('data.description', 'Manipuliert')
            ->call('save')->assertHasNoFormErrors();
        $page->call('save')->assertHasNoFormErrors();

        $this->assertDatabaseHas('support_tickets', ['id' => $ticket->id, 'status' => 'in_progress', 'priority' => 'urgent', 'assignee_id' => $agent->id]);
        $this->assertSame($ticket->subject, $ticket->fresh()->subject);
        $this->assertSame($employee->id, $ticket->fresh()->requester_id);
        Notification::assertSentTo($employee, SupportTicketNotification::class, function (SupportTicketNotification $notification) use ($agent): bool {
            $this->assertTrue($notification->afterCommit);
            $this->assertStringContainsString('New → In progress', $notification->message);
            $this->assertStringContainsString($agent->name, $notification->message);

            return true;
        });
        Notification::assertCount(1);
        Notification::assertNotSentTo($agent, SupportTicketNotification::class);
    }

    public function test_an_employee_cannot_be_assigned_as_a_ticket_handler(): void
    {
        $employee = $this->user();
        $ticket = SupportTicket::factory()->for($employee, 'requester')->create();
        $this->signIn($this->user('support_agent'), 'infravo');
        Notification::fake();

        Livewire::test(EditAgentTicket::class, ['record' => $ticket->id])->fillForm(['assignee_id' => $employee->id])->call('save')->assertHasFormErrors(['assignee_id']);

        $this->assertNull($ticket->fresh()->assignee_id);
        Notification::assertNothingSent();
    }

    public function test_public_dialog_uses_authenticated_author_and_does_not_email_the_employee_for_own_messages(): void
    {
        $employee = $this->user();
        $agent = $this->user('support_agent');
        $ticket = SupportTicket::factory()->for($employee, 'requester')->create();
        Notification::fake();
        $this->signIn($employee);

        Livewire::test(SupportTicketComments::class, ['ticketId' => $ticket->id])->fillForm(['body' => '<p>Ergänzung zum Problem.</p>'])
            ->call('addComment', ['author_id' => $agent->id, 'is_agent' => true])->assertHasNoErrors()->assertSee($employee->name);

        $comment = $ticket->comments()->sole();
        $this->assertSame($employee->id, $comment->author_id);
        $this->assertFalse($comment->is_agent);
        Notification::assertNothingSent();
        $this->signIn($agent, 'infravo');
        Livewire::test(SupportTicketComments::class, ['ticketId' => $ticket->id])->fillForm(['body' => '<p>Bitte die VPN-Verbindung erneut versuchen.</p>'])
            ->call('addComment')->assertHasNoErrors()->assertSee('IT support');

        $this->assertDatabaseCount('support_ticket_comments', 2);
        $this->assertSame($agent->id, $ticket->comments()->first()->author_id);
        Notification::assertSentToTimes($employee, SupportTicketNotification::class, 1);
        Notification::assertNotSentTo($agent, SupportTicketNotification::class);
        $this->signIn($employee);
        $this->get('/support/tickets/'.$ticket->id)->assertOk()->assertSee('VPN-Verbindung erneut versuchen');
    }

    #[DataProvider('invalidMessages')]
    public function test_invalid_messages_do_not_write_or_notify(mixed $body): void
    {
        $employee = $this->user();
        $ticket = SupportTicket::factory()->for($employee, 'requester')->create();
        $this->signIn($employee);
        Notification::fake();

        Livewire::test(SupportTicketComments::class, ['ticketId' => $ticket->id])->set('body', $body)->call('addComment')->assertHasErrors('body');

        $this->assertDatabaseCount('support_ticket_comments', 0);
        Notification::assertNothingSent();
    }

    public static function invalidMessages(): array
    {
        return ['empty' => [''], 'empty HTML' => ['<p><br></p>'], 'invisible' => ['<p>&nbsp; &#8203;</p>'], 'array' => [['author_id' => 1]], 'too long' => [str_repeat('a', 5001)]];
    }

    public function test_foreign_comment_component_returns_404_and_locked_id_cannot_be_changed(): void
    {
        $employee = $this->user();
        $own = SupportTicket::factory()->for($employee, 'requester')->create();
        $other = SupportTicket::factory()->create();
        $this->signIn($employee);

        Livewire::test(SupportTicketComments::class, ['ticketId' => $other->id])->assertNotFound();
        $component = Livewire::test(SupportTicketComments::class, ['ticketId' => $own->id]);
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set('ticketId', $other->id);
    }

    public function test_support_panel_keeps_own_ticket_scope_for_an_employee_who_is_also_an_agent(): void
    {
        $employee = $this->user();
        $employee->assignRole(Role::findOrCreate('support_agent', 'web'));
        $foreign = SupportTicket::factory()->create();
        $this->signIn($employee);

        Livewire::test(SupportTicketComments::class, ['ticketId' => $foreign->id])->assertNotFound();
    }

    public function test_revoked_comment_permission_blocks_an_already_open_component(): void
    {
        $employee = $this->user();
        $ticket = SupportTicket::factory()->for($employee, 'requester')->create();
        $this->signIn($employee);
        $component = Livewire::test(SupportTicketComments::class, ['ticketId' => $ticket->id])->fillForm(['body' => '<p>Nachricht</p>']);
        Role::findByName('support_user', 'web')->revokePermissionTo('CommentOwn:SupportTicket');
        $employee->unsetRelation('roles');
        Notification::fake();

        $component->call('addComment')->assertForbidden();

        $this->assertDatabaseCount('support_ticket_comments', 0);
        Notification::assertNothingSent();
    }

    public function test_html_is_sanitized_in_ticket_and_dialog_and_escaped_in_email(): void
    {
        $employee = $this->user();
        $ticket = SupportTicket::factory()->for($employee, 'requester')->create([
            'subject' => '<img src=x onerror=alert(1)>', 'description' => '<p>Problem<script>alert(1)</script><img src=x onerror=alert(1)></p>',
        ]);
        $this->signIn($employee);

        Livewire::test(SupportTicketComments::class, ['ticketId' => $ticket->id])->fillForm(['body' => '<p>Antwort<script>alert(1)</script><svg onload=alert(1)></svg></p>'])->call('addComment')->assertHasNoErrors();
        $this->get('/support/tickets/'.$ticket->id)->assertOk()->assertSee('&lt;img', false)->assertDontSee('<img src=x', false)->assertDontSee('<svg onload', false)->assertDontSee('<script>alert(1)', false);
        $notification = new SupportTicketNotification($ticket->id, $ticket->number, $ticket->subject, 'Neue Antwort', '<script>alert(1)</script>');
        $mail = $notification->toMail($employee);
        $this->assertStringContainsString('/support/tickets/'.$ticket->id, $mail->actionUrl);
        $html = (string) $mail->render();
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
    }

    public function test_notifications_are_queued_after_commit_and_recheck_recipient_access_at_delivery(): void
    {
        $employee = $this->user();
        $ticket = SupportTicket::factory()->for($employee, 'requester')->create();
        Queue::fake();

        DB::transaction(fn () => $ticket->update(['status' => 'resolved']));

        Queue::assertPushed(SendQueuedNotifications::class, function (SendQueuedNotifications $job) use ($employee): bool {
            return $job->afterCommit && $job->notifiables->contains(fn (User $user): bool => $user->is($employee));
        });
        $notification = new SupportTicketNotification($ticket->id, $ticket->number, $ticket->subject, 'Status', 'Gelöst');
        $this->assertTrue($notification->shouldSend($employee, 'mail'));
        $this->assertFalse($notification->shouldSend(User::factory()->create(), 'mail'));
        $employee->removeRole('support_user');
        $this->assertFalse($notification->shouldSend($employee, 'mail'));
        $employee->assignRole('support_user');
        $ticket->delete();
        $this->assertFalse($notification->shouldSend($employee, 'mail'));
    }

    public function test_support_audit_is_hidden_from_unrelated_users_and_timeline_rechecks_revoked_read_access(): void
    {
        $employee = $this->user();
        $ticket = SupportTicket::factory()->for($employee, 'requester')->create();
        $unrelated = $this->user('panel_user');
        $this->signIn($unrelated, 'infravo');
        $this->assertSame(0, Activity::where('subject_type', SupportTicket::class)->count());
        $agent = $this->user('support_agent');
        $this->signIn($agent, 'infravo');
        Livewire::test(ViewAgentTicket::class, ['record' => $ticket->id])->mountAction('recordHistory')->assertMountedActionModalSee('Changes');
        $source = (new Spatie5ActivitySource(SpatieActivitySource::make()))->forRecord($ticket);
        $this->assertFalse($source->paginate(10)->isEmpty());
        Role::findByName('support_agent', 'web')->revokePermissionTo('View:SupportTicket');
        $agent->unsetRelation('roles');

        $this->expectException(AuthorizationException::class);
        $source->paginate(10);
    }

    public function test_status_email_is_queued_only_after_a_successful_transaction_commit(): void
    {
        $employee = $this->user();
        $ticket = SupportTicket::factory()->for($employee, 'requester')->create();
        config(['queue.default' => 'database']);

        try {
            DB::transaction(function () use ($ticket): void {
                $ticket->update(['status' => 'resolved']);
                $this->assertDatabaseCount('jobs', 0);
                throw new \RuntimeException('Rollback test');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('Rollback test', $exception->getMessage());
        }

        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame('new', $ticket->fresh()->status);
        DB::transaction(function () use ($ticket): void {
            $ticket->fresh()->update(['status' => 'resolved']);
            $this->assertDatabaseCount('jobs', 0);
        });
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_queued_notification_rechecks_permissions_changed_by_another_process(): void
    {
        $employee = $this->user();
        $ticket = SupportTicket::factory()->for($employee, 'requester')->create();
        $notification = new SupportTicketNotification($ticket->id, $ticket->number, $ticket->subject, 'Status', 'Gelöst');
        $this->assertTrue($notification->shouldSend($employee, 'mail'));
        $role = Role::findByName('support_user', 'web');
        $permission = Permission::findByName('ViewOwn:SupportTicket', 'web');
        DB::table('role_has_permissions')->where('role_id', $role->id)->where('permission_id', $permission->id)->delete();
        app('cache')->store(config('permission.cache.store') === 'default' ? null : config('permission.cache.store'))->forget(config('permission.cache.key'));

        $this->assertFalse($notification->shouldSend($employee, 'mail'));
    }

    public function test_permission_seeder_is_idempotent_and_does_not_assign_users_or_restore_revoked_permissions(): void
    {
        $user = $this->user();
        $user->removeRole('support_user');
        $role = Role::findByName('support_user', 'web');
        $role->revokePermissionTo('CreateOwn:SupportTicket');

        $this->seed(SupportPermissionsSeeder::class);

        $this->assertCount(0, $user->fresh()->roles);
        $this->assertFalse($role->fresh()->hasPermissionTo('CreateOwn:SupportTicket'));
        $this->assertSame(9, Permission::where('name', 'like', '%:SupportTicket')->count());
        $this->assertDatabaseCount('support_tickets', 0);
    }
}
