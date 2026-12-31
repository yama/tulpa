<?php

namespace App\View;

use App\Models\PushSubscription;
use App\Models\User;
use App\Services\PushDevice;
use App\Services\WebPushSettings;
use Illuminate\Http\Request;

/**
 * 「プロフィール」に出す、差戻しの通知の設定の今の状態（ExecPlan 037 U2。access-control-and-roles.md「6.19」）。
 *
 * この端末で受け取っているかは、クッキーで見分けた本人の登録が、今の公開の鍵で作られているかで決める。配信先の URL は画面に出さず、
 * ブラウザの側の購読と比べるためのハッシュだけを渡す
 */
final class PushSetting
{
    private function __construct(
        public readonly string $publicKey,
        /** この端末の登録の、配信先のハッシュ（受け取っていなければ null） */
        public readonly ?string $endpointHash,
        /** 登録している端末の数（この端末を含む） */
        public readonly int $count,
    ) {}

    /**
     * 通知を使えない設定なら null
     */
    public static function for(WebPushSettings $settings, Request $request, User $user): ?self
    {
        $publicKey = $settings->usablePublicKey();
        if ($publicKey === null) {
            return null;
        }

        $deviceHash = PushDevice::hash($request);
        $serverKeyHash = PushSubscription::fingerprint($publicKey);
        $subscriptions = PushSubscription::query()->where('user_id', $user->id)->get(['id', 'device_hash', 'server_key_hash', 'endpoint_hash']);
        $current = $subscriptions->first(
            fn (PushSubscription $subscription): bool => $subscription->device_hash === $deviceHash && $subscription->server_key_hash === $serverKeyHash,
        );

        return new self($publicKey, $current?->endpoint_hash, $subscriptions->count());
    }
}
