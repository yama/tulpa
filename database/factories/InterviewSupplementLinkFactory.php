<?php

namespace Database\Factories;

use App\Actions\InterviewSupplementLinkRules;
use App\Models\EngineerLead;
use App\Models\InterviewSupplementLink;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<InterviewSupplementLink>
 */
class InterviewSupplementLinkFactory extends Factory
{
    /**
     * モデルの既定の状態（出したばかりのリンク）
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'engineer_lead_id' => EngineerLead::factory(),
            'token_hash' => InterviewSupplementLinkRules::hash(Str::random(40)),
            'expires_at' => now()->addDays(InterviewSupplementLinkRules::VALID_DAYS),
            'received_count' => 0,
        ];
    }

    /**
     * リンクの元の値を決める
     */
    public function withToken(string $token): static
    {
        return $this->state(['token_hash' => InterviewSupplementLinkRules::hash($token)]);
    }
}
