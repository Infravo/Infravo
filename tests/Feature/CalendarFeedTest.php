<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Filament\Pages\Calendar;
use App\Models\ApplicationSetting;
use App\Models\CalendarEvent;
use App\Models\Contract;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Services\Calendar\CalendarFeed;
use App\Services\Calendar\IcsCalendar;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class CalendarFeedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-19 10:00:00'));
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function taskReader(): User
    {
        $user = User::factory()->create()->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (['ViewAny:Task', 'View:Task', 'ViewAny:CalendarEvent', 'View:CalendarEvent'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    private function feedPath(string $url): string
    {
        return (string) parse_url($url, PHP_URL_PATH);
    }

    public function test_the_link_is_shown_once_and_delivers_the_users_entries_as_ics(): void
    {
        $user = $this->taskReader();
        Task::factory()->create(['title' => 'Patchday; Server, Clients', 'due_on' => '2026-11-24']);
        CalendarEvent::factory()->timed('18:00', '20:00')->create(['title' => 'Firmware-Update', 'starts_on' => '2026-11-27', 'description' => 'geheim']);
        CalendarEvent::factory()->create(['title' => 'Umzug', 'starts_on' => '2026-11-30', 'ends_on' => '2026-12-02']);
        Contract::factory()->create(['name' => 'Mobilfunkvertrag', 'ends_on' => '2026-12-31', 'notice_months' => 1]);
        $this->actingAs($user);

        $page = Livewire::test(Calendar::class)->callAction('subscribe')->assertHasNoActionErrors();
        $url = $page->get('feedUrl');
        $this->assertStringContainsString('/calendar/', $url);
        $page->assertSee($url)->call('dismissFeedUrl')->assertDontSee($url);
        $this->assertSame(hash('sha256', basename($url, '.ics')), $user->fresh()->calendar_feed_token);

        auth()->logout();
        $response = $this->get($this->feedPath($url))->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8');
        $ics = $response->getContent();
        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\n", $ics);
        $this->assertStringContainsString("SUMMARY:Task due: Patchday\\; Server\\, Clients\r\n", $ics);
        $this->assertStringContainsString("DTSTART;VALUE=DATE:20261124\r\nDTEND;VALUE=DATE:20261125\r\n", $ics);
        $this->assertStringContainsString("DTSTART:20261127T170000Z\r\nDTEND:20261127T190000Z\r\n", $ics, 'Local 18:00 is 17:00 UTC in November.');
        $this->assertStringContainsString("DTSTART;VALUE=DATE:20261130\r\nDTEND;VALUE=DATE:20261203\r\n", $ics);
        $this->assertStringNotContainsString('Mobilfunkvertrag', $ics, 'The user may not read contracts.');
        $this->assertStringNotContainsString('geheim', $ics);
        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
        }

        $user->forceFill(['locale' => 'de'])->save();
        $german = $this->get($this->feedPath($url))->assertOk()->getContent();
        $this->assertStringContainsString("SUMMARY:Aufgabe fällig: Patchday\\; Server\\, Clients\r\n", $german, 'The feed uses the subscriber\'s language.');
        $this->assertStringContainsString('Calendar', $german);
    }

    public function test_a_new_link_replaces_the_old_one_and_revoking_disables_it(): void
    {
        $user = $this->taskReader();
        $first = CalendarFeed::issue($user);
        $second = CalendarFeed::issue($user->fresh());

        $this->get($this->feedPath($first))->assertNotFound();
        $this->get($this->feedPath($second))->assertOk();

        $this->actingAs($user);
        Livewire::test(Calendar::class)->callAction('revokeFeed')->assertHasNoActionErrors();
        auth()->logout();
        $this->get($this->feedPath($second))->assertNotFound();
        $this->get('/calendar/'.str_repeat('a', CalendarFeed::TOKEN_LENGTH).'.ics')->assertNotFound();
    }

    public function test_the_link_stops_working_when_the_feature_is_disabled_or_the_user_loses_access(): void
    {
        $user = $this->taskReader();
        $url = CalendarFeed::issue($user);
        $admin = User::factory()->create()->assignRole(Role::findOrCreate('super_admin', 'web'));

        app(ApplicationSettings::class)->save($admin, ['calendar_feed_enabled' => false], (int) (ApplicationSetting::find(1)?->revision ?? 0));
        app()->forgetInstance(ApplicationSettings::class);
        $this->get($this->feedPath($url))->assertNotFound();
        $this->actingAs($user);
        Livewire::test(Calendar::class)->assertActionHidden('subscribe');
        auth()->logout();

        app(ApplicationSettings::class)->save($admin, ['calendar_feed_enabled' => true], (int) (ApplicationSetting::find(1)?->revision ?? 0));
        app()->forgetInstance(ApplicationSettings::class);
        $this->get($this->feedPath($url))->assertOk();
        $user->syncRoles([])->syncPermissions([]);
        $this->get($this->feedPath($url))->assertNotFound();
    }

    public function test_long_lines_are_folded_without_splitting_characters(): void
    {
        $ics = IcsCalendar::render(str_repeat('Ü', 60), [], 'infravo.test');

        $lines = explode("\r\n", $ics);
        $name = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'X-WR-CALNAME:') || str_starts_with($line, ' ')));
        $this->assertSame('X-WR-CALNAME:'.str_repeat('Ü', 60), implode('', array_map(fn (string $line): string => ltrim($line, ' '), $name)));
        foreach ($name as $line) {
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'));
            $this->assertLessThanOrEqual(75, strlen($line));
        }
    }
}
