<?php

namespace Tests\Feature;

use App\Filament\Resources\Contracts\ContractResource;
use App\Filament\Resources\Contracts\Pages\EditContract;
use App\Filament\Resources\Contracts\Pages\ListContracts;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Models\Contract;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\TimelineWindow;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class TimelineZoomTest extends TestCase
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
        foreach (['Task', 'Contract'] as $model) {
            foreach ($canUpdate ? ['ViewAny', 'View', 'Update'] : ['ViewAny', 'View'] as $action) {
                $user->givePermissionTo(Permission::findOrCreate($action.':'.$model, 'web'));
            }
        }
        $this->actingAs($user);

        return $user;
    }

    #[DataProvider('windows')]
    public function test_zoom_selects_inclusive_calendar_window_boundaries(string $zoom, string $anchor, string $start, string $end, string $label): void
    {
        $this->user();
        $this->travelTo(CarbonImmutable::parse($anchor, 'Europe/Berlin'));
        Task::factory()->create(['due_on' => CarbonImmutable::parse($start)->subDay()->toDateString()]);
        $first = Task::factory()->create(['due_on' => $start]);
        $last = Task::factory()->create(['due_on' => $end]);
        Task::factory()->create(['due_on' => CarbonImmutable::parse($end)->addDay()->toDateString()]);

        $page = Livewire::test(ListTasks::class)->call('changeTimelineZoom', $zoom)->assertHasNoErrors();

        $timeline = $page->instance()->getDeadlineTimeline();
        $this->assertSame($label, $timeline['label']);
        $this->assertSame([$first->id, $last->id], collect($timeline['groups'])->pluck('items')->flatten(1)->pluck('id')->all());
        $this->assertSame(0.0, $timeline['groups'][0]['position']);
        $this->assertSame(100.0, $timeline['groups'][1]['position']);
    }

    public static function windows(): array
    {
        return [
            'year' => ['year', '2026-10-14', '2026-01-01', '2026-12-31', '2026'],
            'first half leap year' => ['half', '2024-02-29', '2024-01-01', '2024-06-30', 'First half of 2024'],
            'second half' => ['half', '2026-10-14', '2026-07-01', '2026-12-31', 'Second half of 2026'],
            'first quarter' => ['quarter', '2024-02-29', '2024-01-01', '2024-03-31', 'Q1 2024'],
            'second quarter' => ['quarter', '2026-05-01', '2026-04-01', '2026-06-30', 'Q2 2026'],
            'third quarter' => ['quarter', '2026-08-01', '2026-07-01', '2026-09-30', 'Q3 2026'],
            'fourth quarter' => ['quarter', '2026-10-14', '2026-10-01', '2026-12-31', 'Q4 2026'],
            'month' => ['month', '2026-10-14', '2026-10-01', '2026-10-31', 'October 2026'],
            'leap February' => ['month', '2024-02-10', '2024-02-01', '2024-02-29', 'February 2024'],
            'ordinary February' => ['month', '2025-02-10', '2025-02-01', '2025-02-28', 'February 2025'],
        ];
    }

    #[DataProvider('navigation')]
    public function test_each_zoom_navigates_and_today_returns_to_current_period(string $zoom, string $nextAnchor): void
    {
        $user = $this->user();
        $page = Livewire::test(ListTasks::class)->call('changeTimelineZoom', $zoom);
        $before = $user->fresh()->getAttributes();

        $page->call('moveTimeline', 1)->assertSet('timelineAnchor', $nextAnchor)
            ->call('moveTimeline', -1)->assertSet('timelineAnchor', '2026-10-14')
            ->call('moveTimeline', -1)->call('resetTimelineToToday')->assertSet('timelineAnchor', '2026-10-14');

        $this->assertSame($before, $user->fresh()->getAttributes());
        $this->assertNotNull($page->instance()->getDeadlineTimeline()['today']);
    }

    public static function navigation(): array
    {
        return [['year', '2027-10-14'], ['half', '2027-04-14'], ['quarter', '2027-01-14'], ['month', '2026-11-14']];
    }

    public function test_zoom_change_keeps_the_selected_anchor_and_reload_returns_to_current_period(): void
    {
        $this->user();
        $page = Livewire::test(ListTasks::class)->call('moveTimeline', -1)->call('changeTimelineZoom', 'quarter');
        $this->assertSame('Q4 2025', $page->instance()->getDeadlineTimeline()['label']);
        $this->assertNull($page->instance()->getDeadlineTimeline()['today']);

        $reloaded = Livewire::test(ListTasks::class)->assertSet('timelineZoom', 'quarter')->assertSet('timelineAnchor', '2026-10-14');

        $this->assertSame('Q4 2026', $reloaded->instance()->getDeadlineTimeline()['label']);
    }

    public function test_preferences_are_separate_for_tasks_contracts_and_users_and_survive_new_authentication(): void
    {
        $alice = $this->user();
        $bob = User::factory()->create();

        Livewire::test(ListTasks::class)->call('changeTimelineZoom', 'month', $bob->id)->assertHasNoErrors();
        Livewire::test(ListContracts::class)->call('changeTimelineZoom', 'half')->assertHasNoErrors();
        auth()->logout();
        $this->actingAs($alice->fresh());

        Livewire::test(ListTasks::class)->assertSet('timelineZoom', 'month');
        Livewire::test(ListContracts::class)->assertSet('timelineZoom', 'half');
        $this->assertDatabaseHas('users', ['id' => $alice->id, 'task_timeline_zoom' => 'month', 'contract_timeline_zoom' => 'half']);
        $this->assertDatabaseHas('users', ['id' => $bob->id, 'task_timeline_zoom' => 'year', 'contract_timeline_zoom' => 'year']);
    }

    #[DataProvider('invalidZooms')]
    public function test_invalid_zoom_does_not_write_a_preference(mixed $zoom): void
    {
        $user = $this->user();
        $before = $user->fresh()->getAttributes();

        Livewire::test(ListTasks::class)->call('changeTimelineZoom', $zoom)->assertHasErrors('timelineZoom');

        $this->assertSame($before, $user->fresh()->getAttributes());
    }

    public static function invalidZooms(): array
    {
        return [['week'], [null], [[]], [1]];
    }

    #[DataProvider('lockedState')]
    public function test_client_cannot_rebind_locked_timeline_state(string $property, string $value): void
    {
        $user = $this->user();
        $page = Livewire::test(ListTasks::class);
        $this->expectException(CannotUpdateLockedPropertyException::class);

        try {
            $page->set($property, $value);
        } finally {
            $this->assertSame('year', $user->fresh()->task_timeline_zoom);
        }
    }

    public static function lockedState(): array
    {
        return [['timelineZoom', 'month'], ['timelineAnchor', '2099-01-01']];
    }

    public function test_invalid_navigation_is_rejected_and_revoked_permissions_prevent_preference_writes(): void
    {
        $user = $this->user();
        $page = Livewire::test(ListTasks::class)->call('moveTimeline', 2)->assertHasErrors('timelineDirection')
            ->assertSet('timelineAnchor', '2026-10-14');
        $user->revokePermissionTo('View:Task');

        $page->call('changeTimelineZoom', 'month')->assertForbidden();

        $this->assertSame('year', $user->fresh()->task_timeline_zoom);
    }

    public function test_invalid_stored_preference_defaults_safely_without_repairing_user_data(): void
    {
        $user = $this->user();
        User::query()->whereKey($user->id)->update(['task_timeline_zoom' => 'week']);

        Livewire::test(ListTasks::class)->assertOk()->assertSet('timelineZoom', 'year');

        $this->assertSame('week', $user->fresh()->task_timeline_zoom);
    }

    public function test_grouping_separates_near_dates_at_month_zoom_and_today_uses_berlin(): void
    {
        $this->user();
        foreach (['2026-10-14', '2026-10-16', '2026-10-20'] as $date) {
            Task::factory()->create(['due_on' => $date]);
        }
        $page = Livewire::test(ListTasks::class);
        $this->assertCount(1, $page->instance()->getDeadlineTimeline()['groups']);

        $page->call('changeTimelineZoom', 'month');

        $timeline = $page->instance()->getDeadlineTimeline();
        $this->assertCount(3, $timeline['groups']);
        $this->assertSame(43.33333, $timeline['today']);
        $this->assertSame('31', $timeline['markers'][array_key_last($timeline['markers'])]['label']);
        $this->travelTo(CarbonImmutable::parse('2026-12-31 23:30:00', 'UTC'));
        $window = new TimelineWindow('year', now()->toImmutable());
        $this->assertSame('2027', $window->label);
        Livewire::test(ListTasks::class)->assertSee('Today, 1 Jan 2027')->assertSet('timelineAnchor', '2027-01-01');
    }

    public function test_contracts_use_end_and_existing_notice_calculation_without_invented_events(): void
    {
        $this->user();
        $contract = Contract::factory()->create(['ends_on' => '2026-12-31', 'notice_months' => 3, 'renewal_months' => 12]);
        $zeroNotice = Contract::factory()->create(['ends_on' => '2026-10-31', 'notice_months' => 0]);
        Contract::factory()->create(['starts_on' => '2026-10-14', 'ends_on' => null]);

        $timeline = Livewire::test(ListContracts::class)->assertOk()->assertSee('Contract end')->assertSee('Notice period')
            ->instance()->getDeadlineTimeline();

        $items = collect($timeline['groups'])->pluck('items')->flatten(1)->where('id', $contract->id)->values();
        $this->assertSame(['30 Sep 2026', '31 Dec 2026'], $items->pluck('date')->all());
        $this->assertSame(['notice_due', 'contract_end'], $items->pluck('color')->all());
        $this->assertSame(3, $timeline['count']);
        $this->assertSame(1, collect($timeline['groups'])->pluck('items')->flatten(1)->where('id', $zeroNotice->id)->count());
    }

    public function test_contract_notice_can_be_visible_when_the_end_is_outside_the_window(): void
    {
        $this->user();
        Contract::factory()->create(['ends_on' => '2027-01-31', 'notice_months' => 3]);

        $timeline = Livewire::test(ListContracts::class)->call('changeTimelineZoom', 'quarter')->instance()->getDeadlineTimeline();

        $this->assertSame(1, $timeline['count']);
        $this->assertSame('31 Oct 2026', $timeline['groups'][0]['items'][0]['date']);
        $this->assertSame('notice_due', $timeline['groups'][0]['items'][0]['color']);
    }

    public function test_contract_notice_preserves_the_models_leap_month_rule(): void
    {
        $this->user();
        $this->travelTo(CarbonImmutable::parse('2024-02-10', 'Europe/Berlin'));
        Contract::factory()->create(['starts_on' => '2024-01-01', 'ends_on' => '2024-03-31', 'notice_months' => 1]);

        $timeline = Livewire::test(ListContracts::class)->call('changeTimelineZoom', 'month')->instance()->getDeadlineTimeline();

        $this->assertSame('29 Feb 2024', $timeline['groups'][0]['items'][0]['date']);
        $this->assertSame(100.0, $timeline['groups'][0]['position']);
    }

    public function test_contract_timeline_matches_search_filters_and_all_pages_without_relation_queries(): void
    {
        $this->user();
        $contracts = Contract::factory()->count(11)->create(['name' => 'Wartung', 'ends_on' => '2026-10-31', 'notice_months' => 0]);
        Contract::factory()->create(['name' => 'Wartung Entwurf', 'status' => 'draft', 'ends_on' => '2026-10-31', 'notice_months' => 0]);
        Contract::factory()->create(['name' => 'Andere Lizenz', 'ends_on' => '2026-10-31', 'notice_months' => 0]);
        $page = Livewire::test(ListContracts::class)->set('tableRecordsPerPage', 10)->set('tableSearch', 'Wartung')->filterTable('status', 'active');
        $this->assertCount(10, $page->instance()->getTableRecords());
        DB::enableQueryLog();
        DB::flushQueryLog();

        $timeline = $page->instance()->getDeadlineTimeline();

        $this->assertSame($contracts->modelKeys(), collect($timeline['groups'])->pluck('items')->flatten(1)->pluck('id')->all());
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_contract_points_use_existing_edit_and_view_routes_and_recheck_policies(): void
    {
        $this->user();
        $contract = Contract::factory()->create(['ends_on' => '2026-12-31']);
        Livewire::test(ListContracts::class)->call('openTimelineRecord', $contract->id)
            ->assertRedirect(ContractResource::getUrl('edit', ['record' => $contract]));
        $this->user(canUpdate: false);
        $page = Livewire::test(ListContracts::class)->call('openTimelineRecord', $contract->id)
            ->assertRedirect(ContractResource::getUrl('view', ['record' => $contract]));
        Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'view'
            && ($arguments[0] ?? null) instanceof Contract && $arguments[0]->is($contract) ? false : null);

        $page->call('openTimelineRecord', $contract->id)->assertForbidden();
    }

    public function test_contract_dates_refresh_after_existing_edit_form_save(): void
    {
        $this->user();
        $contract = Contract::factory()->create(['ends_on' => '2026-12-31', 'notice_months' => 1]);
        $page = Livewire::test(ListContracts::class);

        Livewire::test(EditContract::class, ['record' => $contract->id])->fillForm(['ends_on' => '2026-11-30'])->call('save')->assertHasNoFormErrors();
        $page->call('$refresh');

        $this->assertSame(['30 Oct 2026', '30 Nov 2026'], collect($page->instance()->getDeadlineTimeline()['groups'])->pluck('items')->flatten(1)->pluck('date')->all());
        $this->assertDatabaseHas('contracts', ['id' => $contract->id, 'ends_on' => '2026-11-30', 'notice_due_on' => '2026-10-30']);
    }

    public function test_task_modal_save_moves_a_deadline_out_of_the_month_until_navigation_reaches_it(): void
    {
        $this->user();
        $task = Task::factory()->create(['due_on' => '2026-10-14']);
        $page = Livewire::test(ListTasks::class)->call('changeTimelineZoom', 'month')->call('openTimelineRecord', $task->id);

        $page->fillForm(['due_on' => '2026-11-15'])->callMountedAction()->assertHasNoFormErrors()->assertActionNotMounted();

        $this->assertSame(0, $page->instance()->getDeadlineTimeline()['count']);
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'due_on' => '2026-11-15']);
        $page->call('moveTimeline', 1)->call('openTimelineRecord', $task->id)->assertActionDataSet(['due_on' => '2026-11-15']);
        $this->assertSame(1, $page->instance()->getDeadlineTimeline()['count']);
    }

    public function test_filtered_or_unplotted_contract_cannot_be_opened_by_forged_point_id(): void
    {
        $this->user();
        $contract = Contract::factory()->create(['ends_on' => '2026-12-31']);

        Livewire::test(ListContracts::class)->set('tableSearch', 'Kein Treffer')->call('openTimelineRecord', $contract->id)->assertNotFound();
    }

    #[DataProvider('unplottedContracts')]
    public function test_contract_without_a_visible_deadline_cannot_be_opened_from_a_forged_point(?string $end): void
    {
        $this->user();
        $contract = Contract::factory()->create(['starts_on' => '2024-01-01', 'ends_on' => $end, 'notice_months' => 0]);

        Livewire::test(ListContracts::class)->call('openTimelineRecord', $contract->id)->assertNotFound();
    }

    public static function unplottedContracts(): array
    {
        return [[null], ['2025-12-31'], ['2027-01-01']];
    }

    public function test_contract_timeline_hides_record_specific_denials_and_readers_can_save_personal_zoom(): void
    {
        $user = $this->user(canUpdate: false);
        $contract = Contract::factory()->create(['ends_on' => '2026-10-31', 'notice_months' => 0]);
        $page = Livewire::test(ListContracts::class)->call('changeTimelineZoom', 'month')->assertHasNoErrors();
        Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'view'
            && ($arguments[0] ?? null) instanceof Contract && $arguments[0]->is($contract) ? false : null);

        $this->assertSame(0, $page->instance()->getDeadlineTimeline()['count']);
        $this->assertSame('month', $user->fresh()->contract_timeline_zoom);
    }
}
