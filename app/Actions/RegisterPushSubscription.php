<?php

namespace App\Actions;

use App\Exceptions\PushSubscriptionNotSavedException;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\PushSubscriptionInput;
use Illuminate\Support\Facades\DB;
use PDOException;
use SensitiveParameter;

/**
 * エンジニアの端末を、差戻しの通知を受け取る端末として登録する（ExecPlan 037 U2。access-control-and-roles.md「6.19」）。
 *
 * - 持ち主は、渡されたユーザー。送られた値からは決めない
 * - 同じ端末（同じ配信先か、同じクッキー）の前の登録は、誰のものでも消してから足す。1つの端末の持ち主は1人だけで、同じ端末で2回登録しても1件
 * - 上限を超えたら、登録のいちばん古いものから外す
 * - 本人の行をロックしてから、消して数える。同じ人の登録が同時に届いても、1つずつ通る。違う人が同じ配信先を同時に登録すると、
 *   一意制約の違反かデッドロックになりうるので、やり直す。外側のトランザクションの中から呼ばない
 */
final class RegisterPushSubscription
{
    private const ATTEMPTS = 3;

    /**
     * @param  string  $deviceToken  端末を見分ける乱数（PushDevice）
     * @return bool 上限を超えたので、古い端末を外したか
     *
     * @throws PushSubscriptionNotSavedException 保存できなかった
     */
    public function handle(User $user, PushSubscriptionInput $input, #[SensitiveParameter] string $deviceToken): bool
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(fn (): bool => $this->register($user, $input, PushSubscription::fingerprint($deviceToken)));
            } catch (PDOException $exception) {
                if ($attempt >= self::ATTEMPTS) {
                    throw PushSubscriptionNotSavedException::from($exception);
                }
            }
        }
    }

    private function register(User $user, PushSubscriptionInput $input, string $deviceHash): bool
    {
        User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail(['id']);

        $endpointHash = PushSubscription::fingerprint($input->endpoint);
        PushSubscription::query()->where('endpoint_hash', $endpointHash)->delete();
        PushSubscription::query()->where('device_hash', $deviceHash)->delete();

        $subscription = new PushSubscription;
        $subscription->forceFill([
            'user_id' => $user->id,
            'endpoint' => $input->endpoint,
            'endpoint_hash' => $endpointHash,
            'p256dh' => $input->p256dh,
            'auth' => $input->auth,
            'server_key_hash' => $input->serverKeyHash,
            'device_hash' => $deviceHash,
        ])->save();

        $excess = PushSubscription::query()->where('user_id', $user->id)->orderByDesc('id')
            ->skip(PushSubscription::MAX_PER_USER)->take(PHP_INT_MAX)->pluck('id')->all();

        return $excess !== [] && PushSubscription::query()->whereKey($excess)->delete() > 0;
    }
}
