<?php

namespace Tests\Feature\Api;

use App\ApplicationSettings;
use App\Models\ApplicationSetting;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

abstract class ApiTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    protected function enableApi(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
        $this->app->forgetInstance(ApplicationSettings::class);
        app(ApplicationSettings::class)->save($admin, ['api_enabled' => true], ApplicationSetting::query()->find(1)?->revision ?? 0);
        $this->app->forgetInstance(ApplicationSettings::class);

        return $admin;
    }

    /** @param list<string> $abilities */
    protected function administrator(array $abilities = ['read', 'write', 'delete']): User
    {
        $user = $this->enableApi();
        Sanctum::actingAs($user, $abilities);

        return $user;
    }

    /**
     * Benutzer mit Panel-Zugang und genau den angegebenen Spatie-Rechten.
     *
     * @param  list<string>  $permissions
     * @param  list<string>  $abilities
     */
    protected function limitedUser(array $permissions, array $abilities = ['read', 'write', 'delete']): User
    {
        $this->enableApi();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        Sanctum::actingAs($user, $abilities);

        return $user;
    }
}
