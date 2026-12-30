<?php

namespace Database\Factories;

use App\Enums\PasswordResetEventType;
use App\Models\PasswordResetEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 操作（app/Actions）を通さずに行を作るテスト用の道具
 *
 * @extends Factory<PasswordResetEvent>
 */
class PasswordResetEventFactory extends Factory
{
    /**
     * モデルの既定の状態。サーバーの端末から再設定リンクを出した記録
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->engineerRoleOnly(),
            'type' => PasswordResetEventType::LinkIssued,
            'issued_by_user_id' => null,
            'occurred_at' => '2027-02-01 10:00:00',
        ];
    }
}
