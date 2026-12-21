<?php

namespace Database\Factories;

use App\Models\EngineerLead;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EngineerLead>
 */
class EngineerLeadFactory extends Factory
{
    /**
     * モデルの既定の状態
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'profile_text' => fake()->paragraph(),
            'skills' => fake()->sentence(),
        ];
    }
}
