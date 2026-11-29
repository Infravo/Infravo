<?php

namespace Tests\Feature;

use App\Filament\Pages\Calendar;
use App\Models\Asset;
use App\Models\BudgetExpense;
use App\Models\CalendarEvent;
use App\Models\Contract;
use App\Models\DirectoryUser;
use App\Models\DocumentApproval;
use App\Models\ProcurementRequest;
use App\Models\Role;
use App\Models\SoftwareAdvisoryMatch;
use App\Models\SoftwareLicense;
use App\Models\Task;
use App\Models\User;
use App\Models\Vulnerability;
use App\Services\Calendar\CalendarEntry;
use App\Services\Calendar\CalendarSources;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class CalendarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-19 10:00:00'));
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function admin(): User
    {
        $user = User::factory()->create()->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    /** @param list<string> $permissions */
    private function userWith(array $permissions): User
    {
        $user = User::factory()->create()->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);

        return $user;
    }

    /** @return array<string, string> Title => kind of the entries in November 2026 */
    private function november(User $user, ?array $sources = null): array
    {
        $entries = CalendarSources::between($user, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30'), $sources);

        return collect($entries)->mapWithKeys(fn (CalendarEntry $entry): array => [$entry->title => $entry->kind])->all();
    }

    public function test_the_calendar_collects_open_deadlines_from_every_area(): void
    {
        $admin = $this->admin();
        CalendarEvent::factory()->create(['title' => 'Wartungsfenster Firewall', 'starts_on' => '2026-11-21']);
        Task::factory()->create(['title' => 'Backup prüfen', 'due_on' => '2026-11-12']);
        Task::factory()->create(['title' => 'Erledigte Aufgabe', 'due_on' => '2026-11-12', 'status' => 'done']);
        Contract::factory()->create(['name' => 'Mobilfunkvertrag', 'ends_on' => '2026-12-31', 'notice_months' => 1]);
        Contract::factory()->create(['name' => 'Alter Vertrag', 'ends_on' => '2026-11-25', 'notice_months' => 0, 'status' => 'ended']);
        Asset::factory()->create(['name' => 'Notebook 17', 'warranty_until' => '2026-11-28']);
        Asset::factory()->create(['name' => 'Ausgemustert', 'warranty_until' => '2026-11-28', 'status' => 'retired']);
        SoftwareLicense::factory()->create(['valid_until' => '2026-11-27'])->product->forceFill(['name' => 'Adobe Acrobat'])->save();
        $cve = Vulnerability::factory()->exploited()->create(['cve_id' => 'CVE-2026-1111', 'kev_due_on' => '2026-11-24']);
        SoftwareAdvisoryMatch::factory()->create(['security_advisory_id' => null, 'vulnerability_id' => $cve->id]);
        Vulnerability::factory()->exploited()->create(['cve_id' => 'CVE-2026-2222', 'kev_due_on' => '2026-11-24']);
        DocumentApproval::factory()->create(['title' => 'Angebot Server', 'valid_until' => '2026-11-26', 'review_due_on' => '2026-12-10']);
        DB::table('procurement_requests')->where('id', ProcurementRequest::factory()->create(['title' => 'Monitore'])->id)->update(['required_date' => '2026-11-20']);
        BudgetExpense::factory()->create(['name' => 'Wartungspauschale', 'status' => 'expected', 'spent_on' => '2026-11-15', 'due_on' => '2026-11-15']);
        DirectoryUser::factory()->create(['display_name' => 'Erika Muster', 'account_expires_at' => '2026-11-29 23:30:00']);

        $this->assertEquals([
            'Wartungsfenster Firewall' => 'Maintenance', 'Backup prüfen' => 'Task due', 'Mobilfunkvertrag' => 'Notice period',
            'Notebook 17' => 'Warranty ends', 'Adobe Acrobat' => 'License expires', 'CVE-2026-1111' => 'KEV deadline (CISA)',
            'Angebot Server' => 'Quote valid until', 'Monitore' => 'Required by', 'Wartungspauschale' => 'Expense expected',
            'Erika Muster' => 'AD account expires',
        ], $this->november($admin));
        $this->assertSame(['Backup prüfen'], collect(CalendarSources::between($admin, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30')))
            ->filter(fn (CalendarEntry $entry): bool => $entry->overdue)->pluck('title')->all());
        $this->assertSame('2026-11-30', collect(CalendarSources::between($admin, CarbonImmutable::parse('2026-11-30'), CarbonImmutable::parse('2026-11-30')))
            ->firstWhere('title', 'Erika Muster')?->date, 'Expiry times in UTC are converted to the local day.');
        $this->assertEquals(['Backup prüfen' => 'Task due', 'Mobilfunkvertrag' => 'Notice period'], $this->november($admin, ['tasks', 'contracts']));
    }

    public function test_users_only_see_areas_they_may_read(): void
    {
        Task::factory()->create(['title' => 'Backup prüfen', 'due_on' => '2026-11-12']);
        Contract::factory()->create(['name' => 'Mobilfunkvertrag', 'ends_on' => '2026-12-31', 'notice_months' => 1]);
        DB::table('procurement_requests')->where('id', ProcurementRequest::factory()->create(['title' => 'Monitore'])->id)->update(['required_date' => '2026-11-20']);
        DocumentApproval::factory()->create(['title' => 'Angebot Server', 'valid_until' => '2026-11-26']);
        CalendarEvent::factory()->create(['title' => 'Audit', 'starts_on' => '2026-11-21']);

        $user = $this->userWith(['ViewAny:Task', 'View:Task', 'ViewAny:CalendarEvent', 'View:CalendarEvent']);
        $this->assertEquals(['Backup prüfen' => 'Task due', 'Audit' => 'Maintenance'], $this->november($user));
        $this->assertSame(['events', 'tasks'], CalendarSources::available($user));

        $reviewer = $this->userWith(['Review:ProcurementRequest']);
        $this->assertSame(['Monitore'], array_keys($this->november($reviewer)));

        $this->actingAs(User::factory()->create()->assignRole(Role::findOrCreate('panel_user', 'web')));
        $this->get(Calendar::getUrl())->assertForbidden();
    }

    public function test_month_view_lists_entries_per_day_and_links_to_the_day_list(): void
    {
        $this->admin();
        foreach (['Patchday', 'Backup prüfen', 'Lizenzen zählen', 'Rechnung buchen'] as $title) {
            Task::factory()->create(['title' => $title, 'due_on' => '2026-11-24']);
        }
        CalendarEvent::factory()->create(['title' => 'Umzug Serverraum', 'starts_on' => '2026-11-30', 'ends_on' => '2026-12-02']);

        $page = Livewire::test(Calendar::class)->assertOk()
            ->assertSee('November 2026')->assertSee('Umzug Serverraum')->assertSee('+1 more')
            ->call('move', 1)->assertSet('date', '2026-12-01')->assertSee('December 2026')->assertSee('Umzug Serverraum')->assertDontSee('Patchday')
            ->call('goToToday')->call('showDay', '2026-11-24')
            ->assertSet('view_mode', 'list')->assertSet('date', '2026-11-24')
            ->assertSee(['Patchday', 'Backup prüfen', 'Lizenzen zählen', 'Rechnung buchen', 'Umzug Serverraum']);

        $page->set('sources', ['contracts', 'unbekannt'])->assertSet('sources', ['contracts'])->assertDontSee('Patchday')->assertSee('No entries');
    }

    public function test_invalid_url_state_falls_back_to_today_and_the_month_view(): void
    {
        $this->admin();

        Livewire::withQueryParams(['view' => 'jahr', 'date' => '99999-01', 'sources' => ['x']])->test(Calendar::class)->assertOk()
            ->assertSet('view_mode', 'month')->assertSet('date', '2026-11-19')->assertSet('sources', [])->assertSee('November 2026');
    }

    public function test_events_are_created_with_the_clicked_date_and_edited_in_a_modal(): void
    {
        $user = $this->userWith(['ViewAny:CalendarEvent', 'View:CalendarEvent', 'Create:CalendarEvent', 'Update:CalendarEvent']);

        Livewire::test(Calendar::class)
            ->mountAction('createEvent', ['date' => '2026-11-27'])->assertSchemaStateSet(['starts_on' => '2026-11-27'])
            ->setActionData(['title' => 'Firmware-Update', 'category' => 'maintenance', 'starts_time' => '18:00', 'ends_time' => '20:00'])
            ->callMountedAction()->assertHasNoActionErrors();

        $event = CalendarEvent::sole();
        $this->assertSame(['Firmware-Update', '2026-11-27', '18:00', $user->id], [$event->title, $event->starts_on->toDateString(), CalendarEvent::time($event->starts_time), $event->created_by_id]);
        $this->assertSame('27 Nov 2026, 18:00–20:00', $event->period());

        Livewire::test(Calendar::class)->assertSee('Firmware-Update')
            ->callAction('editEvent', ['title' => 'Firmware-Update Firewall', 'ends_on' => '2026-11-26'], ['event' => $event->id])
            ->assertHasActionErrors(['ends_on']);
        Livewire::test(Calendar::class)
            ->callAction('editEvent', ['starts_time' => '18:00', 'ends_time' => '17:00'], ['event' => $event->id])
            ->assertHasActionErrors(['ends_time']);

        Livewire::test(Calendar::class)->callAction('editEvent', ['title' => 'Firmware-Update Firewall'], ['event' => $event->id])->assertHasNoActionErrors();
        $this->assertSame('Firmware-Update Firewall', $event->fresh()->title);
    }

    public function test_readers_cannot_create_or_edit_events(): void
    {
        $this->userWith(['ViewAny:CalendarEvent', 'View:CalendarEvent']);
        $event = CalendarEvent::factory()->create(['title' => 'Audit', 'starts_on' => '2026-11-21']);

        Livewire::test(Calendar::class)->assertOk()->assertSee('Audit')->assertActionHidden('createEvent')
            ->assertDontSee('Create event on 21 Nov 2026')->assertSee('/infravo/calendar-events/'.$event->id);
        $this->get('/infravo/calendar-events/'.$event->id.'/edit')->assertForbidden();
        $this->get('/infravo/calendar-events/'.$event->id)->assertOk()->assertSee('21 Nov 2026 · all day');
    }

    public function test_the_permission_migration_grants_event_rights_to_roles_with_task_rights(): void
    {
        $role = Role::findOrCreate('team', 'web');
        $role->givePermissionTo(Permission::findOrCreate('ViewAny:Task', 'web'), Permission::findOrCreate('View:Task', 'web'));
        Permission::query()->where('name', 'like', '%:CalendarEvent')->delete();

        (require database_path('migrations/2026_11_19_201244_add_calendar_event_permissions.php'))->up();

        $this->assertEqualsCanonicalizing(['ViewAny:CalendarEvent', 'View:CalendarEvent', 'ViewAny:Task', 'View:Task'], $role->fresh()->permissions->pluck('name')->all());
    }
}
