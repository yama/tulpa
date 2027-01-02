<?php

namespace Database\Factories;

use App\Enums\ProjectStatus;
use App\Models\Client;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    /**
     * モデルの既定の状態。状態は稼働前に固定する（ほかの状態が要るテストは引数で渡す）
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $rateMin = fake()->numberBetween(50, 80) * 10000;

        return [
            'client_id' => Client::factory(),
            'title' => fake()->sentence(3),
            'description' => fake()->paragraph(),
            'skills' => fake()->sentence(),
            'rate_min' => $rateMin,
            'rate_max' => $rateMin + fake()->numberBetween(0, 20) * 10000,
            'location' => fake()->city(),
            'utilization_rate' => fake()->randomElement([60, 80, 100]),
            'commercial_flow' => fake()->company().' → 自社',
            'status' => ProjectStatus::BeforeStart,
        ];
    }
}
