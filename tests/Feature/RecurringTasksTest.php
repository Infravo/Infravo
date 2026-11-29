<?php

namespace Tests\Feature;

use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Filament\Resources\Tasks\Pages\ViewTask;
use App\Models\Asset;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskSubtask;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RecurringTasksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-10 09:00:00');
    }

    public function test_finishing_a_recurring_task_creates_the_next_one_with_a_reset_checklist(): void
    {
        $assignee = User::factory()->create();
        $asset = Asset::factory()->create();
        $task = Task::factory()->create(['title' => 'Patchday', 'priority' => 'high', 'assignee_id' => $assignee->id, 'due_on' => '2026-11-12', 'recurrence' => 'monthly']);
        TaskSubtask::factory()->create(['task_id' => $task->id, 'title' => 'Updates prüfen', 'is_completed' => true]);
        $task->assets()->sync([$asset->id]);

        $task->fill(['status' => 'done'])->save();

        $next = Task::where('id', '!=', $task->id)->sole();
        $this->assertSame(['Patchday', 'high', $assignee->id, '2026-12-12', 'todo', 'monthly'], [$next->title, $next->priority, $next->assignee_id, $next->due_on->toDateString(), $next->status, $next->recurrence]);
        $this->assertSame([['Updates prüfen', false]], $next->subtasks->map(fn (TaskSubtask $subtask): array => [$subtask->title, $subtask->is_completed])->all());
        $this->assertSame([$asset->id], $next->assets()->pluck('assets.id')->all());
        $this->assertNotNull($task->fresh()->recurrence_spawned_at);
    }

    public function test_overdue_tasks_skip_to_the_next_future_date_and_reopening_does_not_duplicate(): void
    {
        $task = Task::factory()->create(['due_on' => '2026-09-01', 'recurrence' => 'weekly']);
        $task->fill(['status' => 'done'])->save();

        $this->assertSame('2026-11-17', Task::where('id', '!=', $task->id)->sole()->due_on->toDateString());

        $task->fresh()->fill(['status' => 'in_progress'])->save();
        $task->fresh()->fill(['status' => 'done'])->save();
        $this->assertSame(2, Task::count());
    }

    public function test_tasks_without_recurrence_or_with_other_status_changes_create_nothing(): void
    {
        $plain = Task::factory()->create(['recurrence' => null]);
        $plain->fill(['status' => 'done'])->save();
        $recurring = Task::factory()->create(['recurrence' => 'daily', 'due_on' => '2026-11-10']);
        $recurring->fill(['status' => 'in_progress'])->save();

        $this->assertSame(2, Task::count());
    }

    public function test_the_task_form_saves_and_shows_the_recurrence(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $this->actingAs(User::factory()->create()->assignRole(Role::findOrCreate('super_admin', 'web')));
        $task = Task::factory()->create();

        Livewire::test(EditTask::class, ['record' => $task->id])->fillForm(['recurrence' => 'quarterly'])->call('save')->assertHasNoFormErrors();

        $this->assertSame('quarterly', $task->fresh()->recurrence);
        Livewire::test(ViewTask::class, ['record' => $task->id])->assertSee('Quarterly');
    }
}
