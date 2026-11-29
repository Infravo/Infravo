<?php

namespace Database\Factories;

use App\Models\ProcurementRequest;
use App\Models\ProcurementRequestItem;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Models\Permission;

/** @extends Factory<ProcurementRequest> */
class ProcurementRequestFactory extends Factory
{
    public function definition(): array
    {
        return ['title' => fake()->sentence(3), 'priority' => 'normal', 'requester_id' => User::factory()->afterCreating(function (User $user): void {
            $role = Role::findOrCreate('procurement_requester', 'web');
            $role->givePermissionTo(Permission::findOrCreate('CreateOwn:ProcurementRequest', 'web'));
            $user->assignRole($role);
        })];
    }

    public function create($attributes = [], ?Model $parent = null): ProcurementRequest|Collection
    {
        $models = $this->make($attributes, $parent);
        $create = fn (ProcurementRequest $model): ProcurementRequest => ProcurementRequest::open($model->requester, $model->getAttributes(), [ProcurementRequestItem::factory()->raw()]);

        return $models instanceof ProcurementRequest ? $create($models) : $models->map($create);
    }
}
