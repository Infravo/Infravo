<?php

namespace Tests\Feature;

use App\Filament\Resources\Assets\Pages\EditAsset;
use App\Filament\Resources\SupportTickets\Pages\EditSupportTicket;
use App\Filament\Resources\Tasks\Pages\CreateTask;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Support\Resources\SupportTickets\Pages\CreateSupportTicket;
use App\Models\Asset;
use App\Models\Contract;
use App\Models\DeviceHandover;
use App\Models\ProcurementRequest;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\Task;
use App\Models\User;
use App\Notifications\SupportTicketNotification;
use App\TaskContexts;
use App\TaskEditor;
use App\TicketAssets;
use Database\Seeders\SupportPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class OperationalRelationsTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(string $role = 'super_admin', string $panel = 'infravo'): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel($panel));

        return $user;
    }

    public function test_asset_assignment_saves_a_user_relation_and_keeps_legacy_free_text_available(): void
    {
        $this->signIn();
        $employee = User::factory()->create();
        $asset = Asset::factory()->create(['assigned_to' => 'Frühere Zuständigkeit']);

        Livewire::test(EditAsset::class, ['record' => $asset->id])->fillForm(['assigned_user_id' => $employee->id])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame($employee->id, $asset->fresh()->assigned_user_id);
        $this->assertSame($employee->name, $asset->fresh()->assigned_to);
        $this->assertSame($asset->id, $employee->assets()->sole()->id);
        Livewire::test(EditAsset::class, ['record' => $asset->id])->fillForm(['assigned_user_id' => null, 'assigned_to' => 'Besprechungsraum'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertNull($asset->fresh()->assigned_user_id);
        $this->assertSame('Besprechungsraum', $asset->fresh()->assigned_to);
    }

    public function test_employee_can_select_own_devices_and_ticket_view_exposes_only_basic_device_details(): void
    {
        $this->seed(SupportPermissionsSeeder::class);
        $employee = $this->signIn('support_user', 'support');
        $own = Asset::factory()->withWindowsProductKey()->create(['assigned_user_id' => $employee->id, 'note' => 'Interne geheime Notiz']);
        $foreign = Asset::factory()->create(['assigned_user_id' => User::factory()->create()->id]);
        $this->assertSame([$own->id], array_keys(TicketAssets::options(true)));
        Notification::fake();

        Livewire::test(CreateSupportTicket::class)->fillForm(['category' => 'technical', 'subject' => 'Notebook startet nicht',
            'description' => '<p>Kein Bild.</p>', 'priority' => 'normal', 'asset_ids' => [$own->id]])
            ->call('create')->assertHasNoFormErrors();

        $ticket = SupportTicket::sole();
        $this->assertSame([$own->id], $ticket->assets()->pluck('assets.id')->all());
        $this->get('/support/tickets/'.$ticket->id)->assertOk()->assertSee($own->asset_tag)->assertDontSee($foreign->asset_tag)
            ->assertDontSee('Interne geheime Notiz')->assertDontSee('AAAAA-BBBBB-CCCCC-DDDDD-EEEEE')->assertDontSee('/infravo/assets/'.$own->id);
        $this->assertFalse(Gate::allows('view', $own));
        Notification::assertNothingSent();
    }

    public function test_foreign_device_cannot_be_forged_in_employee_ticket_and_no_ticket_or_notification_is_created(): void
    {
        $this->seed(SupportPermissionsSeeder::class);
        $this->signIn('support_user', 'support');
        $foreign = Asset::factory()->create(['assigned_user_id' => User::factory()->create()->id]);
        Notification::fake();

        Livewire::test(CreateSupportTicket::class)->fillForm(['category' => 'technical', 'subject' => 'Nicht speichern',
            'description' => '<p>Test</p>', 'priority' => 'normal'])->set('data.asset_ids', [$foreign->id])
            ->call('create')->assertHasFormErrors(['asset_ids.0']);

        $this->assertDatabaseCount('support_tickets', 0);
        $this->assertDatabaseCount('asset_support_ticket', 0);
        Notification::assertNothingSent();
    }

    public function test_agent_can_reload_change_and_clear_ticket_devices_without_full_asset_permissions(): void
    {
        $this->seed(SupportPermissionsSeeder::class);
        $this->signIn('support_agent');
        $first = Asset::factory()->create();
        $second = Asset::factory()->create();
        $ticket = SupportTicket::factory()->create();
        $ticket->requester->assignRole(Role::findOrCreate('support_user', 'web'));
        $ticket->assets()->attach($first);
        Notification::fake();

        $page = Livewire::test(EditSupportTicket::class, ['record' => $ticket->id])->assertFormSet(['asset_ids' => [$first->id]])
            ->fillForm(['asset_ids' => [$second->id]])->call('save')->assertHasNoFormErrors();

        $this->assertSame([$second->id], $ticket->assets()->pluck('assets.id')->all());
        $page->fillForm(['asset_ids' => []])->call('save')->assertHasNoFormErrors();
        $this->assertSame([], $ticket->assets()->pluck('assets.id')->all());
        $this->assertFalse(Gate::allows('view', $second));
        Notification::assertSentToTimes($ticket->requester, SupportTicketNotification::class, 2);
    }

    public function test_device_with_ticket_history_cannot_be_deleted(): void
    {
        $asset = Asset::factory()->create();
        $ticket = SupportTicket::factory()->create();
        $ticket->assets()->attach($asset);
        $this->expectException(ValidationException::class);

        try {
            $asset->delete();
        } finally {
            $this->assertModelExists($asset);
            $this->assertSame($asset->id, $ticket->assets()->sole()->id);
        }
    }

    public function test_device_listed_in_a_handover_protocol_cannot_be_deleted(): void
    {
        $asset = Asset::factory()->create();
        $handover = DeviceHandover::factory()->create();
        $handover->assets()->attach($asset);
        $this->expectException(ValidationException::class);

        try {
            $asset->delete();
        } finally {
            $this->assertModelExists($asset);
            $this->assertSame($asset->id, $handover->assets()->sole()->id);
        }
    }

    public function test_task_form_and_kanban_modal_save_multiple_resource_contexts_and_reverse_relations(): void
    {
        $this->signIn();
        $asset = Asset::factory()->create();
        $ticket = SupportTicket::factory()->create();
        $contract = Contract::factory()->create();
        $procurement = ProcurementRequest::factory()->create();
        $contexts = ['asset_ids' => [$asset->id], 'ticket_ids' => [$ticket->id], 'contract_ids' => [$contract->id], 'procurement_ids' => [$procurement->id]];

        Livewire::test(CreateTask::class)->fillForm(['title' => 'Device bereitstellen', ...$contexts])->call('create')->assertHasNoFormErrors();

        $task = Task::sole();
        $this->assertSame($contexts, TaskContexts::details($task));
        $this->assertSame($task->id, $asset->tasks()->sole()->id);
        $this->assertSame($task->id, $ticket->tasks()->sole()->id);
        $this->assertSame($task->id, $contract->tasks()->sole()->id);
        $this->assertSame($task->id, $procurement->tasks()->sole()->id);
        Livewire::test(EditTask::class, ['record' => $task->id])->assertFormSet($contexts);
        $modal = Livewire::test(ListTasks::class)->call('mountAction', 'edit', [], ['recordKey' => (string) $task->id]);
        foreach ($contexts as $field => $ids) {
            $this->assertSame($ids, array_map('intval', $modal->get('mountedActions.0.data.'.$field)));
        }
        $modal->fillForm(['asset_ids' => []])->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame([], $task->assets()->pluck('assets.id')->all());
        $this->assertSame($ticket->id, $task->tickets()->sole()->id);
    }

    public function test_unreadable_context_cannot_be_forged_and_existing_hidden_references_survive_task_edits(): void
    {
        $asset = Asset::factory()->create();
        $task = Task::factory()->create(['title' => 'Unverändert']);
        $task->assets()->attach($asset);
        $user = $this->signIn('panel_user');
        foreach (['ViewAny', 'View', 'Create', 'Update'] as $action) {
            $user->givePermissionTo(Permission::findOrCreate($action.':Task', 'web'));
        }
        $this->assertSame([], TaskContexts::options('asset_ids'));
        $this->assertSame([], TaskContexts::details($task)['asset_ids']);
        $data = ['title' => 'Nicht übernehmen', 'edit_version' => $task->fresh()->details_version, 'asset_ids' => [$asset->id]];
        try {
            TaskEditor::save($task, $data);
            $this->fail('An unreadable device reference was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('asset_ids', $exception->errors());
        }
        $this->assertSame('Unverändert', $task->fresh()->title);

        TaskEditor::save($task->fresh(), ['title' => 'Erlaubte Bearbeitung', 'edit_version' => $task->fresh()->details_version, 'asset_ids' => []]);

        $this->assertSame($asset->id, $task->assets()->sole()->id);
        $this->get('/infravo/tasks/'.$task->id)->assertOk()->assertDontSee($asset->asset_tag);
    }

    public function test_task_created_from_device_detail_prefills_only_an_authorized_source(): void
    {
        $this->signIn();
        $asset = Asset::factory()->create();

        Livewire::withQueryParams(['context' => 'asset_ids', 'context_id' => $asset->id])->test(CreateTask::class)
            ->assertFormSet(['asset_ids' => [$asset->id]])->fillForm(['title' => 'Vom Gerät gestartet'])->call('create')->assertHasNoFormErrors();

        $this->assertSame($asset->id, Task::sole()->assets()->sole()->id);
    }
}
