<?php

namespace Database\Factories;

use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupportTicket>
 */
class SupportTicketFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'requester_id' => User::factory(),
            'subject' => fake()->sentence(),
            'description' => '<p>'.e(fake()->paragraph()).'</p>',
            'status' => 'new',
            'priority' => 'normal',
            'category' => 'technical',
        ];
    }

    public function hardware(): static
    {
        return $this->state(['category' => 'hardware']);
    }

    public function uncategorized(): static
    {
        return $this->state(['category' => null]);
    }
}
