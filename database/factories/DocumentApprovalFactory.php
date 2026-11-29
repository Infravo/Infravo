<?php

namespace Database\Factories;

use App\Models\DocumentApproval;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Permission;

/** @extends Factory<DocumentApproval> */
class DocumentApprovalFactory extends Factory
{
    public function definition(): array
    {
        return ['title' => fake()->sentence(3), 'type' => 'offer', 'supplier_name' => fake()->company(),
            'reference' => fake()->unique()->bothify('ANG-#####'), 'cost_center' => 'IT-100',
            'net_eur' => '100.00', 'gross_eur' => '119.00', 'issued_on' => today()->toDateString(),
            'valid_until' => today()->addDays(14)->toDateString(), 'review_due_on' => today()->addDays(10)->toDateString(),
            'created_by_id' => User::factory()->afterCreating(function (User $user): void {
                $role = Role::findOrCreate('document_reviewer', 'web');
                $role->givePermissionTo(Permission::findOrCreate('Review:DocumentApproval', 'web'));
                $user->assignRole($role);
            })];
    }

    public function invoice(): static
    {
        return $this->state(fn (): array => ['type' => 'invoice', 'valid_until' => null,
            'reference' => fake()->unique()->bothify('RE-#####'), 'payment_due_on' => today()->addDays(30)->toDateString()]);
    }

    public function create($attributes = [], ?Model $parent = null): DocumentApproval|Collection
    {
        $models = $this->make($attributes, $parent);
        $create = fn (DocumentApproval $model): DocumentApproval => DocumentApproval::open(User::findOrFail($model->created_by_id),
            [...$model->getAttributes(), 'net_eur' => $model->net_eur, 'gross_eur' => $model->gross_eur, 'source_net_eur' => $model->source_net_eur, 'source_gross_eur' => $model->source_gross_eur],
            UploadedFile::fake()->image('Original.png'));

        return $models instanceof DocumentApproval ? $create($models) : $models->map($create);
    }
}
