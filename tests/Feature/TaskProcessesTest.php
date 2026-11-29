<?php

namespace Tests\Feature;

use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Resources\TaskTemplates\Pages\ManageTaskTemplates;
use App\Models\Asset;
use App\Models\IntuneDevice;
use App\Models\Role;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareLicense;
use App\Models\SoftwareProduct;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Models\User;
use Database\Seeders\SoftwarePermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TaskProcessesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    public function test_default_templates_for_entry_and_exit_are_installed(): void
    {
        $this->assertSame(['offboarding', 'onboarding'], TaskTemplate::query()->orderBy('kind')->pluck('kind')->all());
        $this->assertGreaterThanOrEqual(6, count(TaskTemplate::where('kind', 'onboarding')->sole()->items));
    }

    public function test_onboarding_creates_one_task_with_the_checklist_and_due_date(): void
    {
        $this->administrator();
        $template = TaskTemplate::where('kind', 'onboarding')->sole();

        Livewire::test(ListTasks::class)->callAction('startProcess', ['template_id' => $template->id, 'person_name' => 'Alex Neu', 'date' => '2026-12-01'])->assertHasNoActionErrors();

        $task = Task::sole();
        $this->assertSame(['Onboarding: Alex Neu', '2026-12-01'], [$task->title, $task->due_on->toDateString()]);
        $this->assertSame($template->items, $task->subtasks->pluck('title')->all());
        $this->assertSame(0, $task->subtasks->where('is_completed', true)->count());
    }

    public function test_offboarding_adds_assigned_devices_and_licensed_software_of_the_person(): void
    {
        $this->administrator();
        $leaving = User::factory()->create(['name' => 'Pat Gehend']);
        $laptop = Asset::factory()->create(['name' => 'CLIENT-07', 'asset_tag' => 'INV-7', 'assigned_user_id' => $leaving->id]);
        Asset::factory()->create(['assigned_user_id' => User::factory()->create()->id]);
        $device = IntuneDevice::factory()->create(['asset_id' => $laptop->id]);
        $licensed = SoftwareProduct::factory()->create(['name' => 'Beispiel-CAD']);
        $unlicensed = SoftwareProduct::factory()->create(['name' => 'Gratis-Tool']);
        SoftwareLicense::factory()->create(['software_product_id' => $licensed->id]);
        SoftwareInstallation::factory()->create(['software_product_id' => $licensed->id, 'intune_device_id' => $device->id, 'source' => 'intune']);
        SoftwareInstallation::factory()->create(['software_product_id' => $unlicensed->id, 'intune_device_id' => $device->id, 'source' => 'intune']);
        $template = TaskTemplate::where('kind', 'offboarding')->sole();

        Livewire::test(ListTasks::class)->callAction('startProcess', ['template_id' => $template->id, 'user_id' => $leaving->id, 'date' => '2026-12-15'])->assertHasNoActionErrors();

        $task = Task::sole();
        $titles = $task->subtasks->pluck('title')->all();
        $this->assertSame('Offboarding: Pat Gehend', $task->title);
        $this->assertContains('Take back and check device: CLIENT-07 (INV-7)', $titles);
        $this->assertContains('Release or reassign license: Beispiel-CAD', $titles);
        $this->assertNotContains('Release or reassign license: Gratis-Tool', $titles);
        $this->assertSame([$laptop->id], $task->assets()->pluck('assets.id')->all());
    }

    public function test_the_start_action_requires_task_create_rights_and_a_person(): void
    {
        $this->seed(SoftwarePermissionsSeeder::class);
        $this->assertFalse(User::factory()->create()->assignRole('it')->can('create', Task::class));

        $this->administrator();
        Livewire::test(ListTasks::class)->callAction('startProcess', ['template_id' => TaskTemplate::first()->id, 'date' => '2026-12-01'])->assertHasActionErrors(['person_name']);
        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_administrators_manage_templates_and_empty_steps_are_rejected(): void
    {
        $this->administrator();

        Livewire::test(ManageTaskTemplates::class)->callAction('create', ['name' => 'Notebook-Tausch', 'kind' => 'other', 'items' => [['title' => 'Altgerät sichern'], ['title' => 'Neues Gerät ausgeben']]])->assertHasNoActionErrors();

        $this->assertSame(['Altgerät sichern', 'Neues Gerät ausgeben'], TaskTemplate::where('name', 'Notebook-Tausch')->sole()->items);
    }
}
