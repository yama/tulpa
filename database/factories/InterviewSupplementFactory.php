<?php

namespace Database\Factories;

use App\Enums\InterviewSupplementSource;
use App\Models\EngineerLead;
use App\Models\InterviewSupplement;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InterviewSupplement>
 */
class InterviewSupplementFactory extends Factory
{
    /**
     * モデルの既定の状態（ログインした本人が書いたもの）
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'engineer_lead_id' => EngineerLead::factory(),
            'source' => InterviewSupplementSource::Engineer,
            'content' => fake()->paragraph(),
            'logged_at' => now(),
        ];
    }

    /**
     * リンクから届いた文
     */
    public function fromLink(): static
    {
        return $this->state(['source' => InterviewSupplementSource::Link]);
    }

    /**
     * 本文を消した跡。リンクから届いた文なら、消した人もいる（fromLink() の後に呼ぶ）
     */
    public function erased(): static
    {
        return $this->state(fn (array $attributes): array => [
            'content' => null,
            'erased_at' => now(),
            ...($attributes['source'] === InterviewSupplementSource::Link ? ['erased_by_user_id' => User::factory()->agent()] : []),
        ]);
    }
}
