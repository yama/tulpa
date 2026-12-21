<?php

namespace Database\Factories;

use App\Models\Engineer;
use App\Models\SkillSheet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SkillSheet>
 */
class SkillSheetFactory extends Factory
{
    /**
     * モデルの既定の状態
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'engineer_id' => Engineer::factory(),
            'skills' => fake()->sentence(),
            'ai_skills' => fake()->sentence(),
            'experience' => fake()->paragraph(),
        ];
    }
}
