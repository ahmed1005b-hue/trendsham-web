<?php

namespace Database\Factories;

use App\Models\StaffReply;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StaffReply>
 */
class StaffReplyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->words(3, true),
            'body' => 'أهلاً {الاسم}، '.fake()->sentence(),
        ];
    }
}
