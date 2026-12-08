<?php

namespace Tests\Feature;

use App\Filament\Resources\Assets\Pages\CreateAsset;
use App\Filament\Resources\Assets\Pages\EditAsset;
use App\Filament\Resources\DeviceHandovers\Pages\CreateDeviceHandover;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\Asset;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class ServiceAccountTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(): User
    {
        $user = User::factory()->create(['name' => 'Ina IT']);
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        return $user;
    }

    public function test_an_administrator_marks_a_user_as_service_account_and_the_change_is_logged(): void
    {
        $this->signIn();
        $user = User::factory()->create();

        Livewire::test(EditUser::class, ['record' => $user->id])->fillForm(['is_service_account' => true])->call('save')->assertHasNoFormErrors();

        $this->assertTrue($user->fresh()->is_service_account);
        $activity = Activity::query()->where('log_name', 'users')->where('subject_id', $user->id)->latest('id')->first();
        $this->assertTrue($activity->attribute_changes['attributes']['is_service_account']);
    }

    public function test_person_pickers_leave_out_service_accounts(): void
    {
        $this->signIn();
        $person = User::factory()->create(['name' => 'Max Person']);
        $scanner = User::factory()->serviceAccount()->create(['name' => 'Max Scanner']);

        Livewire::test(CreateAsset::class)->assertFormFieldExists('assigned_user_id', function (Select $field) use ($person, $scanner): bool {
            $this->assertArrayHasKey($person->id, $field->getOptions());
            $this->assertArrayNotHasKey($scanner->id, $field->getOptions());

            return true;
        });
        Livewire::test(CreateDeviceHandover::class)->assertFormFieldExists('user_id', function (Select $field) use ($person): bool {
            $this->assertSame([$person->id => 'Max Person'], $field->getSearchResults('Max'));

            return true;
        });
    }

    public function test_a_service_account_already_assigned_stays_selectable_on_edit(): void
    {
        $this->signIn();
        $scanner = User::factory()->serviceAccount()->create();
        $asset = Asset::factory()->create(['assigned_user_id' => $scanner->id]);

        Livewire::test(EditAsset::class, ['record' => $asset->id])
            ->assertFormFieldExists('assigned_user_id', fn (Select $field): bool => array_key_exists($scanner->id, $field->getOptions()))
            ->fillForm(['name' => 'Scanner Lager'])->call('save')->assertHasNoFormErrors();

        $this->assertSame($scanner->id, $asset->fresh()->assigned_user_id);
    }
}
