<?php

namespace App\Actions;

use App\Exceptions\PushSubscriptionNotSavedException;
use App\Exceptions\PushSubscriptionRefusedException;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\PushSubscriptionInput;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use PDOException;
use SensitiveParameter;

/**
 * エンジニアの端末を、差戻しの通知を受け取る端末として登録する（ExecPlan 037 U2。access-control-and-roles.md「6.19」）。
 *
 * - 持ち主は、渡されたユーザー。送られた値からは決めない
 * - ロックを待つ間にパスワードが変わっていたら、登録しない。決め直しで本人の登録を全部消した後に（ResetPassword）、前のログインの登録を足さないため。
 *   ログインのときのハッシュの作り直しでも変わるが、そのときも前のログインは次の要求で切れる（auth.session）ので、扱いは同じ
 * - 同じ端末（同じ配信先か、同じクッキー）の前の登録は、誰のものでも消してから足す。1つの端末の持ち主は1人だけで、同じ端末で2回登録しても1件
 * - 上限を超えたら、登録のいちばん古いものから外す
 * - 本人の行をロックしてから、消して数える。同じ人の登録が同時に届いても、1つずつ通る。違う人が同じ配信先を同時に登録すると、
 *   一意制約の違反かデッドロックになりうるので、やり直す。関係の無い人どうしでも、表がほぼ空のときは、無い行を消す操作のロックが重なって
 *   デッドロックになる。すぐにやり直すとまたぶつかるので、人ごとに違う長さだけ待つ。外側のトランザクションの中から呼ばない
 */
final class RegisterPushSubscription
{
    private const ATTEMPTS = 3;

    /** やり直す前に待つ長さの上限（ミリ秒）。やり直すたびに、この分だけ延ばす */
    private const MAX_WAIT_MS = 150;

    /**
     * @param  string  $deviceToken  端末を見分ける乱数（PushDevice）
     * @return bool 上限を超えたので、古い端末を外したか
     *
     * @throws PushSubscriptionNotSavedException 保存できなかった
     * @throws PushSubscriptionRefusedException パスワードが変わっていた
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
                Sleep::for(random_int(1, $attempt * self::MAX_WAIT_MS))->milliseconds();
            }
        }
    }

    private function register(User $user, PushSubscriptionInput $input, string $deviceHash): bool
    {
        $current = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail(['id', 'password']);
        if (! hash_equals($current->getAuthPassword(), $user->getAuthPassword())) {
            throw new PushSubscriptionRefusedException(PushSubscriptionRefusedException::PASSWORD_CHANGED);
        }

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
