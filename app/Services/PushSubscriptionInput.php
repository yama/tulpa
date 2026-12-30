<?php

namespace App\Services;

use App\Exceptions\PushSubscriptionRefusedException;
use App\Models\PushSubscription;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

/**
 * ブラウザから届いた、端末の登録の内容（ExecPlan 037 U2。access-control-and-roles.md「6.19」）。作れるのは、検査を通ったものだけ。
 *
 * 送られた本文を直に読む。要求の入力として読むと、前後の空白を除いた後の値になり、検査した文字列と送られた文字列がずれるため。
 * FormRequest を使わないのは、誤りのときに、送られた URL と鍵がセッションに残るため
 */
final class PushSubscriptionInput
{
    private const P256DH_BYTES = 65;

    private const AUTH_BYTES = 16;

    private function __construct(
        #[SensitiveParameter] public readonly string $endpoint,
        #[SensitiveParameter] public readonly string $p256dh,
        #[SensitiveParameter] public readonly string $auth,
        public readonly string $serverKeyHash,
    ) {}

    /**
     * @param  string  $serverKey  今の公開の鍵
     *
     * @throws PushSubscriptionRefusedException 登録できない内容
     */
    public static function fromJson(#[SensitiveParameter] string $body, string $serverKey): self
    {
        $input = json_decode($body, true, 4);
        $endpoint = is_array($input) ? ($input['endpoint'] ?? null) : null;
        if (! is_array($input) || ! is_string($endpoint)) {
            throw new PushSubscriptionRefusedException(PushSubscriptionRefusedException::MALFORMED);
        }
        if (! PushEndpoint::isAllowed($endpoint)) {
            // 実際の端末が返す配信先に、人が気づけるようにする
            Log::warning('許していない配信先なので、通知を受け取る端末の登録を断った', ['host' => PushEndpoint::hostForLog($endpoint)]);

            throw new PushSubscriptionRefusedException(PushSubscriptionRefusedException::ENDPOINT);
        }

        $p256dh = $input['p256dh'] ?? null;
        $auth = $input['auth'] ?? null;
        if (! is_string($p256dh) || Base64Url::decode($p256dh, self::P256DH_BYTES) === null
            || ! is_string($auth) || Base64Url::decode($auth, self::AUTH_BYTES) === null) {
            throw new PushSubscriptionRefusedException(PushSubscriptionRefusedException::MALFORMED);
        }
        if (($input['server_key'] ?? null) !== $serverKey) {
            throw new PushSubscriptionRefusedException(PushSubscriptionRefusedException::SERVER_KEY);
        }

        return new self($endpoint, $p256dh, $auth, PushSubscription::fingerprint($serverKey));
    }
}
