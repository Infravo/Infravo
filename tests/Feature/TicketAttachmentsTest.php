<?php

namespace Tests\Feature;

use App\DomainAttachments;
use App\Filament\Support\Resources\SupportTickets\Pages\CreateSupportTicket;
use App\Filament\Support\Resources\SupportTickets\Pages\ViewSupportTicket;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use Database\Seeders\SupportPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class TicketAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(DomainAttachments::DISK);
        Notification::fake();
        $this->seed(SupportPermissionsSeeder::class);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));

        return $user;
    }

    private function signIn(User $user, string $panel = 'support'): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel($panel));
    }

    private function png(string $name = 'fehler.png'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 40, 40);
    }

    public function test_employee_attaches_screenshots_when_creating_a_ticket_and_only_valid_files_are_stored(): void
    {
        $employee = $this->user('support_user');
        $this->signIn($employee);

        Livewire::test(CreateSupportTicket::class)->fillForm([
            'category' => 'technical', 'subject' => 'Drucker defekt', 'description' => '<p>Siehe Bild.</p>', 'priority' => 'normal',
            'attachment_files' => [$this->png()],
        ])->call('create')->assertHasNoFormErrors();

        $ticket = SupportTicket::sole();
        $this->assertSame(['fehler.png'], $ticket->media()->where('collection_name', 'attachments')->pluck('name')->all());

        Livewire::test(CreateSupportTicket::class)->fillForm([
            'category' => 'technical', 'subject' => 'Falscher Dateityp', 'description' => '<p>x</p>', 'priority' => 'normal',
            'attachment_files' => [UploadedFile::fake()->create('programm.exe', 10, 'application/x-msdownload')],
        ])->call('create')->assertHasFormErrors(['attachment_files']);
        $this->assertDatabaseCount('support_tickets', 1);
    }

    public function test_requester_can_add_and_download_attachments_but_others_cannot(): void
    {
        $employee = $this->user('support_user');
        $stranger = $this->user('support_user');
        $ticket = SupportTicket::factory()->for($employee, 'requester')->create();
        $this->signIn($employee);

        Livewire::test(ViewSupportTicket::class, ['record' => $ticket->id])
            ->callAction('uploadAttachment', ['file' => $this->png('nachtrag.png')])->assertHasNoActionErrors();
        $media = $ticket->media()->sole();

        $this->get(DomainAttachments::url($ticket, $media))->assertOk();
        $this->signIn($stranger);
        $this->get(DomainAttachments::url($ticket, $media))->assertForbidden();
        $this->assertFalse($stranger->can('uploadAttachment', $ticket));
    }

    public function test_attachments_cannot_be_added_to_closed_tickets_and_only_agents_delete_them(): void
    {
        $employee = $this->user('support_user');
        $agent = $this->user('support_agent');
        $closed = SupportTicket::factory()->for($employee, 'requester')->create(['status' => 'closed']);

        $this->assertFalse($employee->can('uploadAttachment', $closed));
        $open = SupportTicket::factory()->for($employee, 'requester')->create();
        $this->assertTrue($employee->can('uploadAttachment', $open));
        $this->assertFalse($employee->can('deleteAttachment', $open));
        $this->assertTrue($agent->can('deleteAttachment', $open));
        $this->assertTrue($agent->can('uploadAttachment', $open));
    }
}
