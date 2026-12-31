<?php

namespace App\Actions;

use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Throwable;

/**
 * ログアウトか、別の人のログインがあった端末の、差戻しの通知の登録を消す（ExecPlan 037 U3。access-control-and-roles.md「6.19」）。
 *
 * - 端末は、登録のときに置いたクッキーの乱数で見分ける。持ち主は見ない（セッションが切れた後は、誰の登録かが分からないため）
 * - 消せなくても、ログインとログアウトは止めない。例外を投げず、ログに残す。元の例外の文には端末のハッシュが入るので、種類と番号だけにする
 */
final class RemovePushDevice
{
    /**
     * @param  string  $deviceToken  端末を見分ける乱数（PushDevice）
     * @param  User|null  $keepFor  この人の登録なら残す
     * @return bool 処理が済んだか（消す登録が無かったときも true）
     */
    public function handle(#[SensitiveParameter] string $deviceToken, ?User $keepFor = null): bool
    {
        try {
            $subscription = PushSubscription::query()->where('device_hash', PushSubscription::fingerprint($deviceToken));
            if ($keepFor !== null) {
                $subscription->where('user_id', '!=', $keepFor->id);
            }
            $subscription->delete();

            return true;
        } catch (Throwable $exception) {
            Log::error('ログインかログアウトのときに、端末の通知の登録を消せなかった', ['exception' => $exception::class, 'code' => $exception->getCode()]);

            return false;
        }
    }
}
