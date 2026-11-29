<?php

namespace Tests\Feature;

use App\Filament\Resources\Tasks\Pages\CreateTask;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Resources\Tasks\Pages\ViewTask;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Database\Seeders\OperationsPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class TaskBoardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function user(array $actions = ['ViewAny', 'View', 'Create', 'Update', 'Delete', 'Reorder']): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach ($actions as $action) {
            $user->givePermissionTo(Permission::findOrCreate($action.':Task', 'web'));
        }
        $this->actingAs($user);

        return $user;
    }

    public function test_empty_board_is_usable_and_english_without_creating_demo_records(): void
    {
        $this->user();
        $this->get('/infravo/tasks')->assertOk()
            ->assertSee('Create task')->assertSee('Open')->assertSee('In progress')
            ->assertSee('Blocked')->assertSee('Done')->assertSee('No tasks in this column');
        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/infravo/tasks')->assertRedirect('/infravo/login');
    }

    #[DataProvider('readPermissions')]
    public function test_board_and_record_pages_require_both_read_permissions(array $actions): void
    {
        $task = Task::factory()->create(['title' => 'Vertrauliche Aufgabe']);
        $this->user($actions);
        foreach (['/infravo/tasks', '/infravo/tasks/create', '/infravo/tasks/'.$task->id, '/infravo/tasks/'.$task->id.'/edit'] as $url) {
            $this->get($url)->assertForbidden()->assertDontSee('Vertrauliche Aufgabe');
        }
    }

    public static function readPermissions(): array
    {
        return [[[]], [['ViewAny']], [['View']]];
    }

    public function test_super_admin_uses_the_board_without_new_role_grants(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user)->get('/infravo/tasks')->assertOk()->assertSee('Create task');
    }

    public function test_create_and_edit_forms_persist_task_metadata_and_history(): void
    {
        $this->user();
        $assignee = User::factory()->create();
        Livewire::test(CreateTask::class)->fillForm([
            'title' => '  Backup prüfen  ', 'description' => '<p>Wiederherstellung testen.</p>', 'status' => 'todo',
            'priority' => 'high', 'assignee_id' => $assignee->id, 'due_on' => '2026-11-15',
        ])->set('data.position', '999')->call('create')->assertHasNoFormErrors();
        $task = Task::query()->sole();
        $this->assertSame('Backup prüfen', $task->title);
        $this->assertSame('65535.0000000000', $task->position);
        $this->assertSame($assignee->id, $task->assignee_id);
        $this->assertSame('2026-11-15', $task->due_on->format('Y-m-d'));
        $this->assertSame('<p>Wiederherstellung testen.</p>', $task->description);
        $existing = Task::factory()->create(['status' => 'blocked']);
        Livewire::test(EditTask::class, ['record' => $task->id])->fillForm([
            'title' => 'Backup wiederherstellen', 'description' => null, 'status' => 'blocked',
            'priority' => 'urgent', 'assignee_id' => null, 'due_on' => null,
        ])->set('data.position', '-999')->call('save')->assertHasNoFormErrors();
        $task->refresh();
        $this->assertSame('Backup wiederherstellen', $task->title);
        $this->assertSame('blocked', $task->status);
        $this->assertSame('urgent', $task->priority);
        $this->assertSame('<p></p>', $task->description);
        $this->assertNull($task->assignee_id);
        $this->assertNull($task->due_on);
        $this->assertGreaterThan(0, bccomp($task->position, $existing->position, 10));
        $history = Activity::query()->where('subject_type', Task::class)->where('subject_id', $task->id)->get();
        $this->assertSame(['created', 'updated'], $history->pluck('event')->all());
        $this->assertSame('todo', $history->last()->attribute_changes['old']['status']);
        $this->assertSame('blocked', $history->last()->attribute_changes['attributes']['status']);
        $this->get('/infravo/tasks/'.$task->id)->assertOk()->assertSee('Change history')->assertSee('Urgent');
    }

    public function test_card_action_opens_a_prefilled_edit_modal_without_navigation(): void
    {
        $this->user();
        $assignee = User::factory()->create();
        $task = Task::factory()->create([
            'title' => 'Backup prüfen', 'description' => 'Wiederherstellung testen.', 'status' => 'in_progress',
            'priority' => 'high', 'assignee_id' => $assignee->id, 'due_on' => '2026-11-15',
        ]);
        $component = Livewire::test(ListTasks::class);

        $component->call('mountAction', $component->instance()->getBoard()->getCardAction(), [], ['recordKey' => (string) $task->id])
            ->assertActionMounted(['name' => 'edit', 'context' => ['recordKey' => (string) $task->id]])->assertNoRedirect()
            ->assertActionDataSet([
                'title' => 'Backup prüfen', 'description' => '<p>Wiederherstellung testen.</p>', 'status' => 'in_progress',
                'priority' => 'high', 'assignee_id' => $assignee->id, 'due_on' => '2026-11-15',
            ]);
    }

    public function test_edit_modal_saves_metadata_refreshes_cards_and_appends_to_the_selected_column(): void
    {
        $this->user();
        $task = Task::factory()->create(['title' => 'Backup prüfen', 'status' => 'todo']);
        $existing = Task::factory()->create(['status' => 'blocked']);
        $assignee = User::factory()->create(['name' => 'Marina Weber']);

        Livewire::test(ListTasks::class)
            ->call('mountAction', 'edit', [], ['recordKey' => (string) $task->id])
            ->fillForm([
                'title' => 'Backup wiederherstellen', 'description' => '<p>Freigabe abwarten.</p>', 'status' => 'blocked',
                'priority' => 'urgent', 'assignee_id' => $assignee->id, 'due_on' => '2026-11-20',
            ])->set('mountedActions.0.data.position', '-999')->callMountedAction()
            ->assertHasNoFormErrors()->assertActionNotMounted()->assertNoRedirect()
            ->assertSee('Backup wiederherstellen')
            ->assertSee('Urgent')->assertSee('Marina Weber')->assertSee('20 Nov 2026');

        $task->refresh();
        $this->assertSame('Backup wiederherstellen', $task->title);
        $this->assertSame('<p>Freigabe abwarten.</p>', $task->description);
        $this->assertSame('blocked', $task->status);
        $this->assertSame('urgent', $task->priority);
        $this->assertSame($assignee->id, $task->assignee_id);
        $this->assertSame('2026-11-20', $task->due_on->format('Y-m-d'));
        $this->assertGreaterThan(0, bccomp($task->position, $existing->position, 10));
        $this->assertSame(1, Activity::query()->where('subject_type', Task::class)->where('subject_id', $task->id)->where('event', 'updated')->count());
    }

    public function test_edit_modal_rejects_invalid_data_without_writing_or_logging(): void
    {
        $this->user();
        $task = Task::factory()->create(['title' => 'Backup prüfen']);
        $original = $task->fresh()->attributesToArray();

        Livewire::test(ListTasks::class)
            ->call('mountAction', 'edit', [], ['recordKey' => (string) $task->id])
            ->fillForm(['title' => '', 'status' => 'unknown'])->callMountedAction()
            ->assertHasFormErrors(['title' => 'required', 'status'])
            ->assertActionMounted(['name' => 'edit', 'context' => ['recordKey' => (string) $task->id]]);

        $this->assertSame($original, $task->fresh()->attributesToArray());
        $this->assertSame(0, Activity::query()->where('subject_type', Task::class)->where('subject_id', $task->id)->where('event', 'updated')->count());
    }

    public function test_edit_modal_rechecks_update_authorization_before_saving(): void
    {
        $user = $this->user();
        $task = Task::factory()->create(['title' => 'Backup prüfen']);
        $component = Livewire::test(ListTasks::class)
            ->call('mountAction', 'edit', [], ['recordKey' => (string) $task->id])
            ->assertActionMounted(['name' => 'edit', 'context' => ['recordKey' => (string) $task->id]])
            ->fillForm(['title' => 'Unberechtigt geändert']);
        $user->revokePermissionTo('Update:Task');

        $component->call('callMountedAction')->assertOk();

        $this->assertSame('Backup prüfen', $task->fresh()->title);
        $this->assertSame(0, Activity::query()->where('subject_type', Task::class)->where('subject_id', $task->id)->where('event', 'updated')->count());
    }

    #[DataProvider('invalidTasks')]
    public function test_invalid_task_metadata_is_rejected_without_writing_or_logging(array $attributes, string $field): void
    {
        $this->user();
        try {
            Task::factory()->create($attributes);
            $this->fail('Invalid task accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
        $this->assertDatabaseCount('tasks', 0);
        $this->assertSame(0, Activity::query()->where('subject_type', Task::class)->count());
    }

    public static function invalidTasks(): array
    {
        return [
            'blank title' => [['title' => '   '], 'title'],
            'long title' => [['title' => str_repeat('a', 256)], 'title'],
            'long description' => [['description' => str_repeat('a', 10001)], 'description'],
            'unknown status' => [['status' => 'unknown'], 'status'],
            'unknown priority' => [['priority' => 'unknown'], 'priority'],
            'missing user' => [['assignee_id' => 999999], 'assignee_id'],
            'invalid date' => [['due_on' => '2026-02-30'], 'due_on'],
        ];
    }

    public function test_create_form_reports_required_and_invalid_selection_errors(): void
    {
        $this->user();
        Livewire::test(CreateTask::class)->fillForm(['title' => '', 'priority' => 'unknown', 'assignee_id' => 999999])
            ->call('create')->assertHasFormErrors(['title' => 'required', 'priority', 'assignee_id']);
        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_status_move_and_reorder_are_persistent_and_audited(): void
    {
        $this->user();
        $first = Task::factory()->create();
        $second = Task::factory()->create();
        $third = Task::factory()->create();
        $page = Livewire::test(ListTasks::class);
        $page->call('moveCard', (string) $third->id, 'todo', null, (string) $first->id)->assertHasNoErrors();
        $this->assertSame([$third->id, $first->id, $second->id], Task::query()->orderBy('position')->pluck('id')->all());
        $page->call('moveCard', (string) $third->id, 'todo', (string) $first->id, (string) $second->id)->assertHasNoErrors();
        $this->assertSame([$first->id, $third->id, $second->id], Task::query()->orderBy('position')->pluck('id')->all());
        $page->call('moveCard', (string) $third->id, 'in_progress')->assertHasNoErrors()->assertDispatched('kanban-card-moved');
        $this->assertDatabaseHas('tasks', ['id' => $third->id, 'status' => 'in_progress']);
        $this->assertSame('65535.0000000000', $third->fresh()->position);
        $this->assertSame([$third->id], Livewire::test(ListTasks::class)->instance()->getBoard()->getBoardRecords('in_progress')->modelKeys());
        $change = Activity::query()->where('subject_type', Task::class)->where('subject_id', $third->id)->latest('id')->firstOrFail();
        $this->assertSame('todo', $change->attribute_changes['old']['status']);
        $this->assertSame('in_progress', $change->attribute_changes['attributes']['status']);
    }

    #[DataProvider('missingMovePermissions')]
    public function test_forged_move_requires_each_permission_and_changes_nothing(array $actions): void
    {
        $task = Task::factory()->create();
        $this->user($actions);
        $before = $task->fresh()->getRawOriginal();
        Livewire::test(ListTasks::class)->call('moveCard', (string) $task->id, 'done')->assertForbidden();
        $this->assertSame($before, $task->fresh()->getRawOriginal());
        $this->assertSame(1, Activity::query()->withoutGlobalScopes()->where('subject_type', Task::class)->count());
    }

    public static function missingMovePermissions(): array
    {
        return [[['ViewAny', 'View']], [['ViewAny', 'View', 'Update']], [['ViewAny', 'View', 'Reorder']]];
    }

    public function test_revoked_permissions_are_rechecked_on_livewire_updates(): void
    {
        $task = Task::factory()->create();
        $user = $this->user();
        $board = Livewire::test(ListTasks::class);
        $user->revokePermissionTo('Reorder:Task');
        $board->call('moveCard', (string) $task->id, 'done')->assertForbidden();
        $this->assertSame('todo', $task->fresh()->status);
    }

    #[DataProvider('invalidMoves')]
    public function test_forged_invalid_destinations_and_references_are_rejected(string $case): void
    {
        $this->user();
        $task = Task::factory()->create();
        $first = Task::factory()->create(['status' => 'done']);
        $second = Task::factory()->create(['status' => 'done']);
        [$column, $after, $before] = match ($case) {
            'unknown column' => ['unknown', null, null],
            'missing reference' => ['done', '99999', null],
            'wrong column' => ['blocked', (string) $first->id, null],
            'self reference' => ['todo', (string) $task->id, null],
            'reversed references' => ['done', (string) $second->id, (string) $first->id],
            'same references' => ['done', (string) $first->id, (string) $first->id],
            'non-numeric reference' => ['done', $first->id.'invalid', null],
        };
        Livewire::test(ListTasks::class)->call('moveCard', (string) $task->id, $column, $after, $before)->assertHasErrors();
        $this->assertSame('todo', $task->fresh()->status);
        $this->assertSame(3, Activity::query()->where('subject_type', Task::class)->count());
    }

    public static function invalidMoves(): array
    {
        return array_map(fn (string $case): array => [$case], ['unknown column', 'missing reference', 'wrong column', 'self reference', 'reversed references', 'same references', 'non-numeric reference']);
    }

    public function test_missing_card_returns_not_found_and_cannot_change_other_tasks(): void
    {
        $this->user();
        $task = Task::factory()->create();
        Livewire::test(ListTasks::class)->call('moveCard', '99999', 'done')->assertNotFound();
        $this->assertSame('todo', $task->fresh()->status);
    }

    public function test_tightly_packed_positions_are_rebalanced_without_unique_collisions(): void
    {
        $this->user();
        $first = Task::factory()->create(['status' => 'done']);
        $first->update(['position' => '0']);
        $second = Task::factory()->create(['status' => 'done']);
        $third = Task::factory()->create(['status' => 'done']);
        $third->update(['position' => '65535.00001']);
        $moving = Task::factory()->create();

        Livewire::test(ListTasks::class)->call('moveCard', (string) $moving->id, 'done', (string) $second->id, (string) $third->id)
            ->assertHasNoErrors();

        $this->assertSame([$first->id, $second->id, $moving->id, $third->id], Task::query()->where('status', 'done')->orderBy('position')->pluck('id')->all());
        $this->assertSame(4, Task::query()->where('status', 'done')->distinct()->count('position'));
    }

    public function test_read_only_users_cannot_create_edit_or_delete_through_direct_calls(): void
    {
        $this->user(['ViewAny', 'View']);
        $task = Task::factory()->create();
        Livewire::test(CreateTask::class)->assertForbidden();
        Livewire::test(EditTask::class, ['record' => $task->id])->assertForbidden();
        $this->assertFalse(Gate::allows('delete', $task));
        Livewire::test(ViewTask::class, ['record' => $task->id])->assertActionHidden('edit');
        $board = Livewire::test(ListTasks::class);
        $cardAction = $board->instance()->getBoard()->resolveCardAction($board->instance()->getBoardRecordActions(['model' => $task]));
        $this->assertSame(route('filament.infravo.resources.tasks.view', $task), $cardAction->getUrl());
        $board->mountAction('create')->assertActionNotMounted()
            ->call('mountAction', 'edit', [], ['recordKey' => (string) $task->id])->assertActionNotMounted();
        $this->assertDatabaseCount('tasks', 1);
    }

    public function test_create_and_edit_authorization_is_rechecked_after_permissions_are_revoked(): void
    {
        $task = Task::factory()->create();
        $user = $this->user();
        $create = Livewire::test(CreateTask::class)->fillForm(['title' => 'Neue Aufgabe']);
        $edit = Livewire::test(EditTask::class, ['record' => $task->id])->fillForm(['title' => 'Geändert']);
        $user->revokePermissionTo(['Create:Task', 'Update:Task']);
        $create->call('create')->assertForbidden();
        $edit->call('save')->assertForbidden();
        $this->assertDatabaseCount('tasks', 1);
        $this->assertSame($task->title, $task->fresh()->title);
    }

    public function test_html_is_escaped_in_cards_details_and_audit_history(): void
    {
        $this->user();
        $task = Task::factory()->create(['title' => '<script>alert(1)</script>', 'description' => '<img src=x onerror=alert(2)>']);
        $this->get('/infravo/tasks')->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
        $this->get('/infravo/tasks/'.$task->id)->assertOk()->assertDontSee('<img src=x onerror=alert(2)>', false)->assertSee('&lt;img src=x onerror=alert(2)&gt;', false);
    }

    public function test_search_finds_tasks_by_title_and_description(): void
    {
        $this->user();
        Task::factory()->create(['title' => 'Monitor prüfen', 'description' => 'Backup wiederherstellen']);
        Task::factory()->create(['title' => 'Lizenz prüfen']);
        Livewire::test(ListTasks::class)->set('tableSearch', 'Backup')->assertSee('Monitor prüfen')->assertDontSee('Lizenz prüfen');
    }

    public function test_permission_seeding_is_idempotent_and_does_not_create_tasks_or_grant_roles(): void
    {
        $this->seed(OperationsPermissionsSeeder::class);
        $this->seed(OperationsPermissionsSeeder::class);
        $this->assertSame(6, Permission::query()->where('name', 'like', '%:Task')->count());
        $this->assertDatabaseHas('permissions', ['name' => 'Reorder:Task']);
        $this->assertDatabaseCount('tasks', 0);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('role_has_permissions', 0);
    }

    public function test_task_audit_is_hidden_without_task_read_permissions(): void
    {
        $task = Task::factory()->create();
        $user = $this->user();
        $this->assertSame(1, Activity::query()->where('subject_type', Task::class)->where('subject_id', $task->id)->count());
        $user->revokePermissionTo('View:Task');
        $this->assertSame(0, Activity::query()->where('subject_type', Task::class)->count());
        Livewire::test(ListTasks::class)->assertForbidden();
    }
}
