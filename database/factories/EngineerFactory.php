<?php

namespace Database\Factories;

use App\Models\Engineer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Engineer>
 */
class EngineerFactory extends Factory
{
    /**
     * モデルの既定の状態
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // engineer() は Engineer も作るので、二重にならないよう、ロールだけの状態を使う
            'user_id' => User::factory()->engineerRoleOnly(),
        ];
    }
}
