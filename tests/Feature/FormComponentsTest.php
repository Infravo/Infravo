<?php

namespace Tests\Feature;

use App\Filament\InitialsAvatarProvider;
use App\Filament\OperationsForms;
use App\Filament\Resources\Tasks\Pages\CreateTask;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class FormComponentsTest extends TestCase
{
    use RefreshDatabase;

    private function administrator(): User
    {
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    public function test_default_avatars_are_generated_locally_with_initials(): void
    {
        $user = User::factory()->create(['name' => 'Erika Beispiel']);

        $url = app(InitialsAvatarProvider::class)->get($user);

        $this->assertStringStartsWith('data:image/svg+xml;base64,', $url);
        $svg = base64_decode(substr($url, strlen('data:image/svg+xml;base64,')));
        $this->assertStringContainsString('>EB</text>', $svg);
        $this->assertStringNotContainsString('href=', $svg);
    }

    public function test_user_options_show_an_avatar_and_the_escaped_name_without_the_email(): void
    {
        $this->administrator();
        $user = User::factory()->create(['name' => '<script>alert(1)</script>', 'email' => 'geheim@firma.test']);

        $html = OperationsForms::userOptions([$user->id => $user->name])[$user->id];

        $this->assertStringContainsString('<img src="data:image/svg+xml;base64,', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('geheim@firma.test', $html);
    }

    public function test_user_options_load_all_avatars_with_a_fixed_number_of_queries(): void
    {
        $this->administrator();
        $users = User::factory()->count(8)->create();
        foreach ($users as $user) {
            $user->avatar()->forceCreate(['path' => $user->id.'.jpg', 'synced_at' => now()]);
        }

        DB::enableQueryLog();
        $options = OperationsForms::userOptions($users->pluck('name', 'id')->all());

        $this->assertCount(8, $options);
        $this->assertStringContainsString('/avatars/'.$users->first()->id, $options[$users->first()->id]);
        $this->assertLessThanOrEqual(2, count(DB::getQueryLog()));
    }

    public function test_the_checklist_renders_as_a_list_with_a_new_entry_input_and_saves_its_items(): void
    {
        $this->administrator();

        Livewire::test(CreateTask::class)->assertSee('New item: type and press Enter')->assertDontSee('Add checklist item')
            ->fillForm(['title' => 'Mit Checkliste', 'subtasks' => [
                ['id' => '11111111-1111-4111-8111-111111111111', 'title' => 'Erster', 'is_completed' => true],
                ['id' => '22222222-2222-4222-8222-222222222222', 'title' => 'Zweiter', 'is_completed' => false],
            ]])->call('create')->assertHasNoFormErrors();

        $this->assertSame(['Erster', 'Zweiter'], Task::sole()->subtasks()->orderBy('position')->pluck('title')->all());
    }
}
