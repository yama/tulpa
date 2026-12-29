<?php

namespace Database\Factories;

use App\Actions\InvitationRules;
use App\Models\Invitation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Invitation>
 */
class InvitationFactory extends Factory
{
    /**
     * モデルの既定の状態（今、発行した招待）
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => InvitationRules::newUuid(),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'token_hash' => InvitationRules::hash(InvitationRules::newToken()),
            'expires_at' => InvitationRules::newExpiry(),
        ];
    }

    /**
     * 登録リンクの値を決める
     */
    public function withToken(string $token): static
    {
        return $this->state(['token_hash' => InvitationRules::hash($token)]);
    }
}
