<?php

namespace Database\Factories;

use App\Models\CalendarEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CalendarEvent> */
class CalendarEventFactory extends Factory
{
    public function definition(): array
    {
        return ['title' => fake()->sentence(3), 'category' => 'maintenance', 'starts_on' => now()->toDateString()];
    }

    public function timed(string $from = '09:00', string $to = '11:00'): static
    {
        return $this->state(fn (): array => ['starts_time' => $from, 'ends_time' => $to]);
    }
}
