<?php

namespace Database\Factories;

use App\Models\DocumentApproval;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class DocumentCommentFactory extends Factory
{
    public function definition(): array
    {
        return ['document_approval_id' => DocumentApproval::factory(), 'author_id' => User::factory(),
            'author_name' => fake()->name(), 'body' => fake()->sentence()];
    }
}
