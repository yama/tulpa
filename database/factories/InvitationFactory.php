<?php

namespace Database\Factories;

use App\Actions\InvitationRules;
use App\Enums\InvitationType;
use App\Models\ClientContact;
use App\Models\Invitation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Invitation>
 */
class InvitationFactory extends Factory
{
    /**
     * モデルの既定の状態（今、発行したエンジニアの招待）
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => InvitationRules::newUuid(),
            'type' => InvitationType::Engineer,
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'token_hash' => InvitationRules::hash(InvitationRules::newToken()),
            'expires_at' => InvitationRules::newExpiry(),
        ];
    }

    /**
     * クライアント担当者の招待にする。氏名とメールアドレスは担当者の行と同じ
     */
    public function forContact(ClientContact $contact): static
    {
        return $this->state([
            'type' => InvitationType::ClientContact,
            'client_contact_id' => $contact->id,
            'name' => $contact->name,
            'email' => $contact->email,
        ]);
    }

    /**
     * エージェントの招待にする
     */
    public function forAgent(): static
    {
        return $this->state(['type' => InvitationType::Agent]);
    }

    /**
     * 登録リンクの値を決める
     */
    public function withToken(string $token): static
    {
        return $this->state(['token_hash' => InvitationRules::hash($token)]);
    }
}
