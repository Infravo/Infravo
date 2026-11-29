<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\DeadlineReminders;
use App\Models\Asset;
use App\Models\Contract;
use App\Models\DeadlineReminder;
use App\Models\Role;
use App\Models\User;
use App\Notifications\DeadlineReminderNotification;
use Carbon\CarbonImmutable;
use Database\Seeders\SoftwarePermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class DeadlineRemindersTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        Notification::fake();
        $this->today = CarbonImmutable::parse('2026-11-02');
        $this->seed(SoftwarePermissionsSeeder::class);
    }

    private function itUser(): User
    {
        $user = User::factory()->create();
        $user->assignRole('it');

        return $user;
    }

    public function test_warranty_support_and_contract_notice_deadlines_are_reported_once_per_stage(): void
    {
        $it = $this->itUser();
        $warranty = Asset::factory()->create(['name' => 'Notebook A', 'warranty_until' => '2026-11-20']);
        Asset::factory()->create(['name' => 'Notebook B', 'support_until' => '2026-11-05']);
        Asset::factory()->create(['name' => 'Ausgemustert', 'status' => 'retired', 'warranty_until' => '2026-11-03']);
        Asset::factory()->create(['name' => 'Weit weg', 'warranty_until' => '2027-06-01']);
        Contract::factory()->create(['name' => 'Wartungsvertrag', 'status' => 'active', 'ends_on' => '2026-12-01', 'notice_months' => 1]);

        $this->assertSame(3, DeadlineReminders::run($this->today));

        Notification::assertSentToTimes($it, DeadlineReminderNotification::class, 1);
        Notification::assertSentTo($it, DeadlineReminderNotification::class, fn (DeadlineReminderNotification $notification): bool => collect($notification->items)->pluck('name')->sort()->values()->all() === ['Notebook A', 'Notebook B', 'Wartungsvertrag']
            && collect($notification->items)->firstWhere('name', 'Wartungsvertrag')['days'] === -1);
        $this->assertSame(0, DeadlineReminders::run($this->today));
        $this->assertSame(30, DeadlineReminder::where('subject_id', $warranty->id)->where('kind', 'warranty')->value('stage'));

        $this->assertSame(2, DeadlineReminders::run($this->today->addDays(7)));
    }

    public function test_changed_due_dates_are_reminded_again_and_disabling_stops_reminders(): void
    {
        $this->itUser();
        $asset = Asset::factory()->create(['warranty_until' => '2026-11-04']);
        $this->assertSame(1, DeadlineReminders::run($this->today));

        $asset->forceFill(['warranty_until' => '2026-11-10'])->save();
        $this->assertSame(1, DeadlineReminders::run($this->today));

        app(ApplicationSettings::class)->save(User::factory()->create()->assignRole(Role::findOrCreate('super_admin', 'web')), ['deadline_reminders_enabled' => false], 0);
        $asset->forceFill(['warranty_until' => '2026-11-03'])->save();
        $this->assertSame(0, DeadlineReminders::run($this->today));
    }

    public function test_nothing_is_recorded_while_nobody_holds_the_it_role(): void
    {
        Asset::factory()->create(['warranty_until' => '2026-11-04']);

        $this->assertSame(0, DeadlineReminders::run($this->today));
        $this->assertDatabaseCount('deadline_reminders', 0);

        $this->itUser();
        $this->assertSame(1, DeadlineReminders::run($this->today));
    }
}
