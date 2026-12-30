<?php

namespace Database\Factories;

use App\Enums\InterviewNoteAudience;
use App\Models\EngineerLead;
use App\Models\InterviewNote;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InterviewNote>
 */
class InterviewNoteFactory extends Factory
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
            'author_user_id' => User::factory()->agent(),
            'audience' => InterviewNoteAudience::Internal,
            'content' => fake()->paragraph(),
            'logged_at' => now(),
        ];
    }

    /**
     * 本文を消してある
     */
    public function erased(): static
    {
        return $this->state(['content' => null, 'erased_by_user_id' => User::factory()->agent(), 'erased_at' => now()]);
    }
}
