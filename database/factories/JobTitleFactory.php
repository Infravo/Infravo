<?php

namespace Database\Factories;

use App\Eur;
use App\Models\JobTitle;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends Factory<JobTitle>
 */
class JobTitleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->jobTitle(),
            'approval_limit_cents' => 0,
        ];
    }

    public function withApprovalLimit(string $amount = '2500.00'): static
    {
        return $this->state(fn (array $attributes): array => ['approval_limit_cents' => Eur::parse($amount)]);
    }

    public function create($attributes = [], ?Model $parent = null): JobTitle|Collection
    {
        $models = $this->make($attributes, $parent);
        $actor = User::whereHas('roles', fn ($query) => $query->where('name', 'super_admin'))->first();
        if ($actor === null) {
            $actor = User::factory()->create();
            $actor->assignRole(Role::findOrCreate('super_admin', 'web'));
        }
        $create = fn (JobTitle $title): JobTitle => $title->saveForAdministration($actor, $title->getAttributes());

        return $models instanceof JobTitle ? $create($models) : $models->map($create);
    }
}
