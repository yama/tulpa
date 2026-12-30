<?php

namespace Database\Factories;

use App\Models\EngineerLead;
use App\Models\InterviewSupplement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InterviewSupplement>
 */
class InterviewSupplementFactory extends Factory
{
    /**
     * モデルの既定の状態
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'engineer_lead_id' => EngineerLead::factory(),
            'content' => fake()->paragraph(),
            'logged_at' => now(),
        ];
    }

    /**
     * 本文を消した跡
     */
    public function erased(): static
    {
        return $this->state(['content' => null, 'erased_at' => now()]);
    }
}
