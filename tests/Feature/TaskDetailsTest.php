<?php

namespace Tests\Feature;

use App\Filament\Resources\Tasks\Pages\CreateTask;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Resources\Tasks\Pages\ViewTask;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskLink;
use App\Models\TaskSubtask;
use App\Models\User;
use App\TaskEditor;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class TaskDetailsTest extends TestCase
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

    private function editor(Task $task): Testable
    {
        return Livewire::test(ListTasks::class)->call('mountAction', 'edit', [], ['recordKey' => (string) $task->id]);
    }

    private function data(Task $task, array $changes = []): array
    {
        $task->refresh();

        return [...$task->attributesToArray(), ...TaskEditor::details($task), ...$changes];
    }

    public function test_user_picker_and_civil_date_save_reload_and_clear_without_exposing_name_markup(): void
    {
        $this->user();
        $assignee = User::factory()->create(['name' => '<img src=x onerror=alert(1)>']);
        $task = Task::factory()->create(['assignee_id' => $assignee->id, 'due_on' => '2026-10-25']);

        $page = Livewire::test(EditTask::class, ['record' => $task->id])->assertOk()
            ->assertFormSet(['assignee_id' => $assignee->id, 'due_on' => '2026-10-25'])
            ->assertDontSee('<img src=x onerror=alert(1)>', false)
            ->fillForm(['title' => 'Zuständigkeit bestätigt'])->call('save')->assertHasNoFormErrors();

        $this->assertSame($assignee->id, $task->fresh()->assignee_id);
        $this->assertSame('2026-10-25', $task->fresh()->due_on->format('Y-m-d'));
        $page->fillForm(['assignee_id' => null, 'due_on' => null])->call('save')->assertHasNoFormErrors();
        $this->assertNull($task->fresh()->assignee_id);
        $this->assertNull($task->fresh()->due_on);
    }

    public function test_modal_renames_checks_reorders_removes_and_adds_checklist_points(): void
    {
        $this->user();
        $task = Task::factory()->create();
        $first = TaskSubtask::factory()->for($task)->create(['title' => 'Alt', 'position' => 0]);
        $second = TaskSubtask::factory()->for($task)->create(['title' => 'Prüfen', 'position' => 1]);

        $component = $this->editor($task)->fillForm(['subtasks' => [
            ['id' => (string) $second->id, 'title' => 'Protokolle geprüft', 'is_completed' => true],
            ['id' => '11111111-1111-4111-8111-111111111111', 'title' => 'Wiederherstellung testen', 'is_completed' => false],
        ]])->callMountedAction()->assertHasNoFormErrors()->assertActionNotMounted();

        $this->assertModelMissing($first);
        $this->assertDatabaseHas('task_subtasks', ['id' => $second->id, 'task_id' => $task->id, 'title' => 'Protokolle geprüft', 'is_completed' => true, 'position' => 0]);
        $this->assertDatabaseHas('task_subtasks', ['task_id' => $task->id, 'title' => 'Wiederherstellung testen', 'is_completed' => false, 'position' => 1]);
        $this->assertDatabaseCount('task_subtasks', 2);
        $this->assertSame('todo', $task->fresh()->status);
        $component->assertSee('1 / 2 done');
        $properties = Activity::query()->where('subject_type', Task::class)->where('subject_id', $task->id)->where('event', 'checklist_updated')->sole()->properties;
        $this->assertSame(1, $properties->get('completed'));
        $this->assertSame(2, $properties->get('total'));
    }

    public function test_flex_checklist_reopens_completed_points_and_keeps_their_ids_across_repeated_saves(): void
    {
        $this->user();
        $task = Task::factory()->create();
        $point = TaskSubtask::factory()->for($task)->create(['title' => 'Bereits geprüft', 'is_completed' => true, 'position' => 0]);

        $page = Livewire::test(EditTask::class, ['record' => $task->id]);

        $row = collect($page->get('data.subtasks'))->first();
        $this->assertSame((string) $point->id, $row['id']);
        $this->assertSame('Bereits geprüft', $row['title']);
        $this->assertTrue($row['is_completed']);
        $page->call('save')->assertHasNoFormErrors()->call('save')->assertHasNoFormErrors();
        $this->assertDatabaseCount('task_subtasks', 1);
        $this->assertDatabaseHas('task_subtasks', ['id' => $point->id, 'task_id' => $task->id, 'title' => 'Bereits geprüft', 'is_completed' => true]);
        $this->assertSame(0, Activity::query()->where('event', 'checklist_updated')->count());
    }

    #[DataProvider('invalidFlexChecklistRows')]
    public function test_invalid_flex_items_show_a_checklist_error_without_saving_any_task_changes(array $rows): void
    {
        $this->user();
        $task = Task::factory()->create(['title' => 'Unverändert']);

        $this->editor($task)->fillForm(['title' => 'Nicht speichern', 'subtasks' => $rows])
            ->callMountedAction()->assertHasFormErrors();

        $this->assertSame('Unverändert', $task->fresh()->title);
        $this->assertDatabaseCount('task_subtasks', 0);
    }

    public static function invalidFlexChecklistRows(): array
    {
        $row = ['id' => '11111111-1111-4111-8111-111111111111', 'title' => 'Prüfen', 'is_completed' => false];

        return [
            'unrecognized identifier' => [[array_replace($row, ['id' => 'unbekannt'])]],
            'title exceeds database limit' => [[array_replace($row, ['title' => str_repeat('a', 256)])]],
            'more than 100 points' => [array_map(fn (int $index): array => array_replace($row, ['id' => sprintf('%08d-1111-4111-8111-111111111111', $index)]), range(1, 101))],
        ];
    }

    public function test_create_and_edit_pages_share_checklist_and_inverse_link_persistence(): void
    {
        $this->user();
        $blocker = Task::factory()->create(['title' => 'Freigabe']);

        Livewire::test(CreateTask::class)->fillForm([
            'title' => 'Neue Aufgabe',
            'subtasks' => [['id' => '11111111-1111-4111-8111-111111111111', 'title' => 'Erster Punkt', 'is_completed' => false]],
            'links' => [['target_id' => $blocker->id, 'type' => 'blocked_by']],
        ])->call('create')->assertHasNoFormErrors();

        $task = Task::query()->where('title', 'Neue Aufgabe')->sole();
        $point = $task->subtasks()->sole();
        $this->assertDatabaseHas('task_links', ['source_id' => $blocker->id, 'target_id' => $task->id, 'type' => 'blocker']);
        $edit = Livewire::test(EditTask::class, ['record' => $task->id])
            ->fillForm(['subtasks' => [['id' => (string) $point->id, 'title' => 'Erster Punkt', 'is_completed' => true]]])
            ->call('save')->assertHasNoFormErrors();
        $edit->fillForm(['title' => 'Erneut gespeichert'])->call('save')->assertHasNoFormErrors();

        $this->assertTrue($point->fresh()->is_completed);
        $this->assertSame('Erneut gespeichert', $task->fresh()->title);
        $this->assertSame([['target_id' => $task->id, 'type' => 'blocks']], TaskEditor::details($blocker->fresh())['links']);
        $this->get('/infravo/tasks/'.$task->id)->assertOk()->assertSee('Erster Punkt')->assertSee('is blocked by')->assertSee('Freigabe');
    }

    #[DataProvider('progressStates')]
    public function test_cards_show_progress_only_for_existing_points_and_keep_descriptions_in_the_form(int $total, int $completed): void
    {
        $this->user();
        $task = Task::factory()->create(['description' => 'Nur in der Beschreibung sichtbar.']);
        TaskSubtask::factory()->count($total)->for($task)->sequence(fn (Sequence $sequence): array => [
            'position' => $sequence->index, 'is_completed' => $sequence->index < $completed,
        ])->create();

        $response = $this->get('/infravo/tasks')->assertOk();
        $document = new DOMDocument;
        @$document->loadHTML($response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $card = $xpath->query('//div[@data-card-id="'.$task->id.'"]')->item(0);
        $progress = $xpath->query('.//progress', $card);

        $this->assertStringNotContainsString('Nur in der Beschreibung sichtbar.', $card->textContent);
        $this->assertSame($total > 0 ? 1 : 0, $progress->length);
        if ($total > 0) {
            $this->assertSame((string) $completed, $progress->item(0)->getAttribute('value'));
            $this->assertSame((string) $total, $progress->item(0)->getAttribute('max'));
        }
        $this->assertSame('todo', $task->fresh()->status);
        $this->editor($task)->assertActionDataSet(['description' => '<p>Nur in der Beschreibung sichtbar.</p>']);
        $this->get('/infravo/tasks/'.$task->id)->assertOk()->assertSee('Nur in der Beschreibung sichtbar.');
    }

    public static function progressStates(): array
    {
        return ['no points' => [0, 0], 'partly completed' => [2, 1], 'all completed' => [2, 2]];
    }

    public function test_direct_detail_page_edit_action_uses_the_same_checklist_save_boundary(): void
    {
        $this->user();
        $task = Task::factory()->create();

        Livewire::test(ViewTask::class, ['record' => $task->id])->mountAction('edit')
            ->fillForm(['subtasks' => [['id' => '11111111-1111-4111-8111-111111111111', 'title' => 'Auch über die Detailaktion', 'is_completed' => true]]])
            ->callMountedAction()->assertHasNoFormErrors();

        $this->assertDatabaseHas('task_subtasks', ['task_id' => $task->id, 'title' => 'Auch über die Detailaktion', 'is_completed' => true]);
    }

    public function test_inverse_and_symmetric_links_share_one_row_and_can_be_removed_from_either_end(): void
    {
        $this->user();
        $task = Task::factory()->create();
        $blocked = Task::factory()->create();
        $related = Task::factory()->create();

        $this->editor($task)->fillForm(['links' => [
            ['target_id' => $blocked->id, 'type' => 'blocks'],
            ['target_id' => $related->id, 'type' => 'linked'],
        ]])->callMountedAction()->assertHasNoFormErrors();

        $this->assertDatabaseCount('task_links', 2);
        $this->assertSame([['target_id' => $task->id, 'type' => 'blocked_by']], TaskEditor::details($blocked->fresh())['links']);
        $this->assertSame([['target_id' => $task->id, 'type' => 'linked']], TaskEditor::details($related->fresh())['links']);
        $this->editor($blocked)->callMountedAction()->assertHasNoFormErrors();
        $this->assertDatabaseCount('task_links', 2);
        $this->editor($blocked)->fillForm(['links' => []])->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame([['target_id' => $related->id, 'type' => 'linked']], TaskEditor::details($task->fresh())['links']);
        $this->editor($related)->fillForm(['links' => []])->callMountedAction()->assertHasNoFormErrors();
        $this->assertDatabaseCount('task_links', 0);
        $this->assertSame('todo', $blocked->fresh()->status);
    }

    #[DataProvider('invalidLinks')]
    public function test_invalid_links_do_not_change_the_task_or_checklist(string $case): void
    {
        $this->user();
        $task = Task::factory()->create(['title' => 'Unverändert']);
        $target = Task::factory()->create();
        $links = match ($case) {
            'self' => [['target_id' => $task->id, 'type' => 'linked']],
            'duplicate' => [['target_id' => $target->id, 'type' => 'linked'], ['target_id' => $target->id, 'type' => 'linked']],
            'missing' => [['target_id' => 999999, 'type' => 'blocks']],
        };
        $historyCount = Activity::query()->count();

        $this->editor($task)->fillForm([
            'title' => 'Ungültig geändert', 'links' => $links,
            'subtasks' => [['id' => '11111111-1111-4111-8111-111111111111', 'title' => 'Nicht anlegen', 'is_completed' => false]],
        ])->callMountedAction()->assertHasFormErrors([$case === 'duplicate' ? 'links.1.target_id' : 'links.0.target_id']);

        $this->assertSame('Unverändert', $task->fresh()->title);
        $this->assertDatabaseCount('task_links', 0);
        $this->assertDatabaseCount('task_subtasks', 0);
        $this->assertSame($historyCount, Activity::query()->count());
    }

    public static function invalidLinks(): array
    {
        return ['self' => ['self'], 'duplicate' => ['duplicate'], 'missing' => ['missing']];
    }

    public function test_forged_checklist_id_cannot_change_or_move_another_tasks_point(): void
    {
        $this->user();
        $task = Task::factory()->create(['title' => 'Unverändert']);
        $foreign = TaskSubtask::factory()->create(['title' => 'Fremder Punkt']);

        $this->editor($task)->fillForm([
            'title' => 'Nicht speichern',
            'subtasks' => [['id' => (string) $foreign->id, 'title' => 'Übernommen', 'is_completed' => true]],
        ])->callMountedAction()->assertHasFormErrors(['subtasks'])
            ->assertMountedActionModalSee('This checklist item does not belong to this task.');

        $this->assertDatabaseHas('task_subtasks', ['id' => $foreign->id, 'task_id' => $foreign->task_id, 'title' => 'Fremder Punkt', 'is_completed' => false]);
        $this->assertSame('Unverändert', $task->fresh()->title);
        $this->assertDatabaseCount('task_subtasks', 1);
    }

    public function test_unavailable_targets_are_hidden_and_existing_hidden_links_are_preserved(): void
    {
        $this->user();
        $task = Task::factory()->create();
        $hidden = Task::factory()->create(['title' => 'Nicht sichtbares Ziel']);
        TaskLink::factory()->create(['source_id' => $task->id, 'target_id' => $hidden->id]);
        Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'view' && ($arguments[0] ?? null) instanceof Task && $arguments[0]->id === $hidden->id ? false : null);

        $this->assertSame([], TaskEditor::details($task)['links']);
        $this->assertArrayNotHasKey($hidden->id, TaskEditor::targets($task, ''));
        $this->assertNull(TaskEditor::targetLabel($hidden->id));
        $this->get('/infravo/tasks/'.$task->id)->assertOk()->assertDontSee('Nicht sichtbares Ziel');
        TaskEditor::save($task, $this->data($task, ['title' => 'Sichtbare Änderung']));
        $this->assertDatabaseCount('task_links', 1);
        $this->editor($task)->fillForm(['links' => [['target_id' => $hidden->id, 'type' => 'linked']]])
            ->callMountedAction()->assertHasFormErrors(['links.0.target_id']);
        $this->assertDatabaseCount('task_links', 1);
    }

    public function test_denied_target_update_rolls_back_task_checklist_links_and_audit_together(): void
    {
        $this->user();
        $task = Task::factory()->create(['title' => 'Unverändert']);
        $target = Task::factory()->create();
        $historyCount = Activity::query()->count();
        Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'update' && ($arguments[0] ?? null) instanceof Task && $arguments[0]->id === $target->id ? false : null);

        try {
            TaskEditor::save($task, $this->data($task, [
                'title' => 'Nicht speichern', 'subtasks' => [['title' => 'Nicht speichern', 'is_completed' => false]],
                'links' => [['target_id' => $target->id, 'type' => 'blocks']],
            ]));
            $this->fail('An unauthorized relationship was saved.');
        } catch (AuthorizationException) {
            $this->assertSame('Unverändert', $task->fresh()->title);
            $this->assertDatabaseCount('task_subtasks', 0);
            $this->assertDatabaseCount('task_links', 0);
            $this->assertSame($historyCount, Activity::query()->count());
        }
    }

    public function test_concurrent_inverse_edit_cannot_erase_a_new_relationship(): void
    {
        $this->user();
        $source = Task::factory()->create();
        $target = Task::factory()->create(['title' => 'Zielaufgabe']);
        $stale = $this->editor($target);

        $this->editor($source)->fillForm(['links' => [['target_id' => $target->id, 'type' => 'blocks']]])
            ->callMountedAction()->assertHasNoFormErrors();
        $stale->fillForm(['title' => 'Veraltete Änderung'])->callMountedAction()->assertHasFormErrors(['title'])
            ->assertMountedActionModalSee('The task has been changed in the meantime.');

        $this->assertSame('Zielaufgabe', $target->fresh()->title);
        $this->assertDatabaseHas('task_links', ['source_id' => $source->id, 'target_id' => $target->id, 'type' => 'blocker']);
    }

    public function test_cancel_and_forged_read_only_actions_leave_checklists_and_links_unchanged(): void
    {
        $user = $this->user();
        $task = Task::factory()->create();
        $point = TaskSubtask::factory()->for($task)->create(['title' => 'Original']);
        $this->editor($task)->fillForm(['subtasks' => []])->unmountAction()->assertActionNotMounted();
        $user->revokePermissionTo(['Update:Task', 'Create:Task']);

        Livewire::test(ListTasks::class)->set('mountedActions', [[
            'name' => 'edit', 'arguments' => [], 'context' => ['recordKey' => (string) $task->id],
            'data' => ['title' => 'Manipuliert', 'edit_version' => 0, 'subtasks' => [], 'links' => []],
        ]])->call('callMountedAction');

        $this->assertDatabaseHas('task_subtasks', ['id' => $point->id, 'title' => 'Original', 'is_completed' => false]);
        $this->assertSame($task->title, $task->fresh()->title);
        $this->assertDatabaseCount('task_links', 0);
    }

    public function test_deleting_a_task_removes_its_checklist_and_links_but_preserves_the_other_task(): void
    {
        $this->user();
        $task = Task::factory()->create();
        $other = Task::factory()->create();
        TaskSubtask::factory()->for($task)->create();
        $otherPoint = TaskSubtask::factory()->for($other)->create();
        TaskLink::factory()->create(['source_id' => $task->id, 'target_id' => $other->id, 'type' => 'linked']);

        Livewire::test(EditTask::class, ['record' => $task->id])->callAction('delete');

        $this->assertModelMissing($task);
        $this->assertModelExists($other);
        $this->assertModelExists($otherPoint);
        $this->assertDatabaseCount('task_subtasks', 1);
        $this->assertDatabaseCount('task_links', 0);
        $this->assertSame(1, $other->fresh()->details_version);
    }

    public function test_checklist_titles_and_linked_task_titles_are_escaped_in_details(): void
    {
        $this->user();
        $task = Task::factory()->create();
        TaskSubtask::factory()->for($task)->create(['title' => '<img src=x onerror=alert(1)>']);
        $other = Task::factory()->create(['title' => '<script>alert(2)</script>']);
        TaskLink::factory()->create(['source_id' => $task->id, 'target_id' => $other->id]);

        $this->get('/infravo/tasks/'.$task->id)->assertOk()
            ->assertSee('&lt;img src=x onerror=alert(1)&gt;', false)->assertDontSee('<img src=x onerror=alert(1)>', false)
            ->assertSee('&lt;script&gt;alert(2)&lt;/script&gt;', false)->assertDontSee('<script>alert(2)</script>', false);
        $this->editor($task)->assertMountedActionModalDontSee('<img src=x onerror=alert(1)>', false);
    }

    public function test_board_progress_uses_counts_without_loading_each_cards_checklist(): void
    {
        $this->user();
        Task::factory()->count(4)->has(TaskSubtask::factory()->count(2), 'subtasks')->create();
        DB::enableQueryLog();

        $this->get('/infravo/tasks')->assertOk()->assertSee('0 / 2 done');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $individualChecklistReads = array_filter($queries, fn (array $query): bool => preg_match('/^select\b[^()]*\bfrom\s+["`]task_subtasks["`]/i', $query['query']) === 1);
        $this->assertCount(0, $individualChecklistReads);
    }
}
