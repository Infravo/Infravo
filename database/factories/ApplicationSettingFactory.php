<?php

namespace Database\Factories;

use App\ApplicationSettings;
use App\Models\ApplicationSetting;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/** @extends Factory<ApplicationSetting> */
class ApplicationSettingFactory extends Factory
{
    public function definition(): array
    {
        return ['values' => ['app_name' => 'Infravo']];
    }

    public function create($attributes = [], ?Model $parent = null): ApplicationSetting|Collection
    {
        $model = $this->make($attributes, $parent);
        $actor = User::whereHas('roles', fn ($query) => $query->where('name', 'super_admin'))->first();
        if ($actor === null) {
            $actor = User::factory()->create();
            $actor->assignRole(Role::findOrCreate('super_admin', 'web'));
        }
        $settings = app(ApplicationSettings::class);
        $settings->save($actor, [...($model->values ?? []), ...($model->secrets ?? [])], $settings->record()?->revision ?? 0);

        return ApplicationSetting::findOrFail(1);
    }
}
