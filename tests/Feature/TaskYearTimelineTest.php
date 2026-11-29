<?php

namespace Tests\Feature;

use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class TaskYearTimelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'Europe/Berlin'));
    }

    private function user(bool $canUpdate = true): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach ($canUpdate ? ['ViewAny', 'View', 'Update'] : ['ViewAny', 'View'] as $action) {
            $user->givePermissionTo(Permission::findOrCreate($action.':Task', 'web'));
        }
        $this->actingAs($user);

        return $user;
    }

    public function test_only_authorized_current_year_deadlines_are_included(): void
    {
        $this->user();
        $first = Task::factory()->create(['due_on' => '2026-01-01']);
        $last = Task::factory()->create(['due_on' => '2026-12-31', 'status' => 'done']);
        $hidden = Task::factory()->create(['due_on' => '2026-05-01']);
        Task::factory()->create(['due_on' => null]);
        Task::factory()->create(['due_on' => '2025-12-31']);
        Task::factory()->create(['due_on' => '2027-01-01']);
        Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'view'
            && ($arguments[0] ?? null) instanceof Task && $arguments[0]->is($hidden) ? false : null);

        $timeline = Livewire::test(ListTasks::class)->assertOk()->instance()->getDeadlineTimeline();

        $this->assertSame(2026, $timeline['year']);
        $this->assertSame(2, $timeline['count']);
        $this->assertSame([$first->id, $last->id], collect($timeline['groups'])->pluck('items')->flatten(1)->pluck('id')->all());
        $this->assertSame(0.0, $timeline['groups'][0]['position']);
        $this->assertSame(100.0, $timeline['groups'][1]['position']);
    }

    #[DataProvider('calendarPositions')]
    public function test_positions_use_calendar_days_including_leap_years(string $today, string $due, float $expected): void
    {
        $this->user();
        $this->travelTo(CarbonImmutable::parse($today, 'Europe/Berlin'));
        Task::factory()->create(['due_on' => $due]);

        $timeline = Livewire::test(ListTasks::class)->assertOk()->instance()->getDeadlineTimeline();

        $this->assertSame($expected, $timeline['groups'][0]['position']);
        $this->assertSame(12, count($timeline['markers']));
        $this->assertSame('Mar', $timeline['markers'][2]['label']);
    }

    public static function calendarPositions(): array
    {
        return [
            'leap day' => ['2024-02-29', '2024-02-29', 16.16438],
            'non leap March' => ['2025-03-01', '2025-03-01', 16.20879],
            'after daylight saving change' => ['2026-04-01', '2026-04-01', 24.72527],
        ];
    }

    public function test_year_and_today_follow_berlin_at_the_utc_year_boundary(): void
    {
        $this->user();
        $this->travelTo(CarbonImmutable::parse('2026-12-31 23:30:00', 'UTC'));
        Task::factory()->create(['due_on' => '2027-01-01']);

        $timeline = Livewire::test(ListTasks::class)->assertOk()->instance()->getDeadlineTimeline();

        $this->assertSame(2027, $timeline['year']);
        $this->assertSame(0.0, $timeline['today']);
        $this->assertSame(1, $timeline['count']);
    }

    public function test_search_matches_board_titles_and_descriptions_and_clears(): void
    {
        $this->user();
        $titleMatch = Task::factory()->create(['title' => 'Backup prüfen', 'due_on' => '2026-02-01']);
        $descriptionMatch = Task::factory()->create(['description' => 'Backup wiederherstellen', 'due_on' => '2026-08-01']);
        Task::factory()->create(['title' => 'Lizenz verlängern', 'due_on' => '2026-06-01']);

        $page = Livewire::test(ListTasks::class)->set('tableSearch', 'Backup')->assertOk();

        $timeline = $page->instance()->getDeadlineTimeline();
        $this->assertSame([$titleMatch->id, $descriptionMatch->id], collect($timeline['groups'])->pluck('items')->flatten(1)->pluck('id')->all());
        $page->set('tableSearch', 'No matches')->assertSee('No matching tasks in the period 2026.');
        $this->assertSame(0, $page->instance()->getDeadlineTimeline()['count']);
        $page->set('tableSearch', '');
        $this->assertSame(3, $page->instance()->getDeadlineTimeline()['count']);
    }

    public function test_timeline_respects_board_query_scope_without_column_pagination_or_relation_queries(): void
    {
        $this->user();
        $tasks = Task::factory()->count(3)->create(['due_on' => '2026-06-01']);
        $excluded = Task::factory()->create(['due_on' => '2026-04-01']);
        $page = Livewire::test(ListTasks::class)->set('columnCardLimits', ['todo' => 1]);
        $page->instance()->getTable()->query(Task::query()->whereKeyNot($excluded->id));
        DB::enableQueryLog();
        DB::flushQueryLog();

        $timeline = $page->instance()->getDeadlineTimeline();

        $this->assertSame($tasks->modelKeys(), collect($timeline['groups'])->pluck('items')->flatten(1)->pluck('id')->all());
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_close_dates_form_a_group_with_every_task_and_a_precise_date_label(): void
    {
        $this->user();
        $tasks = collect(['2026-10-14', '2026-10-14', '2026-10-23', '2026-10-24'])
            ->map(fn (string $date): Task => Task::factory()->create(['due_on' => $date]));

        $timeline = Livewire::test(ListTasks::class)->assertOk()->instance()->getDeadlineTimeline();

        $this->assertCount(2, $timeline['groups']);
        $this->assertSame($tasks->take(3)->pluck('id')->all(), array_column($timeline['groups'][0]['items'], 'id'));
        $this->assertSame('3 tasks · 14 Oct 2026 – 23 Oct 2026', $timeline['groups'][0]['label']);
        $this->assertSame('2026-10-24', $timeline['groups'][1]['date']);
    }

    public function test_timeline_click_reuses_native_edit_and_refreshes_after_due_date_save(): void
    {
        $this->user();
        $task = Task::factory()->create(['due_on' => '2026-02-01']);
        $page = Livewire::test(ListTasks::class)->call('openTimelineRecord', $task->id)
            ->assertActionMounted(['name' => 'edit', 'context' => ['recordKey' => (string) $task->id]])
            ->assertActionDataSet(['due_on' => '2026-02-01'])->assertNoRedirect();

        $page->fillForm(['due_on' => '2026-11-15'])->callMountedAction()->assertHasNoFormErrors()->assertActionNotMounted();

        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'due_on' => '2026-11-15']);
        $this->assertSame('2026-11-15', $page->instance()->getDeadlineTimeline()['groups'][0]['date']);
        $page->call('openTimelineRecord', $task->id)->fillForm(['due_on' => null])->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame(0, $page->instance()->getDeadlineTimeline()['count']);
    }

    public function test_reader_uses_the_existing_authorized_detail_page(): void
    {
        $this->user(canUpdate: false);
        $task = Task::factory()->create(['due_on' => '2026-06-01']);

        Livewire::test(ListTasks::class)->call('openTimelineRecord', $task->id)
            ->assertActionNotMounted()->assertRedirect(TaskResource::getUrl('view', ['record' => $task]));
    }

    public function test_point_rechecks_read_authorization_before_opening(): void
    {
        $user = $this->user();
        $task = Task::factory()->create(['due_on' => '2026-06-01']);
        $page = Livewire::test(ListTasks::class);
        $user->revokePermissionTo('View:Task');

        $page->call('openTimelineRecord', $task->id)->assertForbidden();
    }

    public function test_filtered_out_point_is_not_resolvable_by_forged_id(): void
    {
        $this->user();
        $task = Task::factory()->create(['title' => 'Nicht im Ergebnis', 'due_on' => '2026-06-01']);

        Livewire::test(ListTasks::class)->set('tableSearch', 'Backup')->call('openTimelineRecord', $task->id)->assertNotFound();
    }

    public function test_record_specific_denial_prevents_opening_a_point(): void
    {
        $this->user();
        $task = Task::factory()->create(['due_on' => '2026-06-01']);
        $page = Livewire::test(ListTasks::class);
        Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'view'
            && ($arguments[0] ?? null) instanceof Task && $arguments[0]->is($task) ? false : null);

        $page->call('openTimelineRecord', $task->id)->assertForbidden();
    }

    #[DataProvider('unplottedDeadlines')]
    public function test_tasks_without_a_current_year_deadline_are_not_resolvable_as_points(?string $due): void
    {
        $this->user();
        $task = Task::factory()->create(['due_on' => $due]);

        Livewire::test(ListTasks::class)->call('openTimelineRecord', $task->id)->assertNotFound();
    }

    public static function unplottedDeadlines(): array
    {
        return [[null], ['2025-12-31'], ['2027-01-01']];
    }

    public function test_empty_year_keeps_axis_and_escapes_task_titles(): void
    {
        $this->user();
        $page = Livewire::test(ListTasks::class)->assertOk()->assertSee('Due dates · 2026')
            ->assertSee('Jan')->assertSee('Dec')->assertSee('Today')->assertSee('No matching tasks in the period 2026.');
        Task::factory()->create(['title' => '<img src=x onerror=alert(1)>', 'due_on' => '2026-06-01']);

        $page->call('$refresh')->assertSee('<img src=x onerror=alert(1)>')->assertDontSee('<img src=x onerror=alert(1)>', false);
    }
}
