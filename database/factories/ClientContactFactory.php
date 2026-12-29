<?php

namespace Database\Factories;

use App\Models\Client;
use App\Models\ClientContact;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClientContact>
 */
class ClientContactFactory extends Factory
{
    /**
     * モデルの既定の状態。ユーザーは結ばない（結ぶときは for(User::factory()->clientContact()) などで渡す）
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
        ];
    }

    /**
     * 無効にした担当者
     */
    public function deactivated(): static
    {
        return $this->state(['is_active' => false]);
    }
}
