<?php

namespace Database\Factories;

use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Base64Url;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * 操作（app/Actions）を通さずに行を作るテスト用の道具
 *
 * @extends Factory<PushSubscription>
 */
class PushSubscriptionFactory extends Factory
{
    /**
     * モデルの既定の状態。架空の配信先の、1台の端末
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/'.Str::random(40);

        return [
            'user_id' => User::factory()->engineerRoleOnly(),
            'endpoint' => $endpoint,
            'endpoint_hash' => PushSubscription::fingerprint($endpoint),
            'p256dh' => Base64Url::encode("\x04".random_bytes(64)),
            'auth' => Base64Url::encode(random_bytes(16)),
            'server_key_hash' => PushSubscription::fingerprint(Str::random(40)),
            'device_hash' => PushSubscription::fingerprint(Str::random(40)),
        ];
    }
}
