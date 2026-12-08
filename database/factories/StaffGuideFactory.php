<?php

namespace Database\Factories;

use App\Models\StaffGuide;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StaffGuide>
 */
class StaffGuideFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(4),
            'section' => null,
            'steps' => implode("\n", fake()->sentences(3)),
            'position' => 0,
        ];
    }
}
