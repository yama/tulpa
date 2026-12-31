<?php

namespace App\Actions;

use App\Enums\PasswordResetEventType;
use App\Exceptions\PasswordResetFailedException;
use App\Exceptions\UnusableResetLinkException;
use App\Models\PasswordResetEvent;
use App\Models\PushSubscription;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use SensitiveParameter;

/**
 * 再設定リンクを開いた本人が、パスワードを決め直す（ExecPlan 026 U1。access-control-and-roles.md「6.9」）
 *
 * - 変えるのは本人のパスワードだけ。ほかのログインは、パスワードのハッシュが変わることで、次の要求から切れる（auth.session）
 * - ハッシュの照合は、ロックの前に1回だけ行う。ロックの中で行うと、同時に送ったときの待ち時間から、登録の有無が分かる
 * - 本人の行をロックした後、照合したリンクがまだ使えることを、保存されたハッシュが同じかで確かめ直す。同じリンクの2つ目と、待つ間に
 *   出し直された前のリンクは、ここで使えないリンクになる。外側のトランザクションの中から呼ばない（読み取りの時点がロックの前に決まらないように）
 * - 差戻しの通知を受け取る端末の登録も、本人の分を全部消す（ExecPlan 037 U3。同「6.19」）
 * - パスワード・リンクと登録の消し込み・記録は一緒に成り立つ。どれかに失敗したら、どれも元のまま残る
 */
final class ResetPassword
{
    /**
     * @return User 決め直した人（知らせのメールは、確定した後に呼ぶ側が送る。SendPasswordChangedNotice）
     *
     * @throws UnusableResetLinkException リンクとメールアドレスの組が使えない
     */
    public function handle(#[SensitiveParameter] string $token, #[SensitiveParameter] string $email, #[SensitiveParameter] string $password): User
    {
        return PasswordResetFailedException::guard(function (Closure $at) use ($token, $email, $password): User {
            $at('人を探す');
            $found = User::query()->where('email', $email)->first(['id', 'email']);
            $at('リンクを読んで照合する');
            $verified = PasswordResetRules::verify($found, $token);

            // 時間のかかるハッシュは、ロックの前に済ませる
            $at('パスワードのハッシュを作る');
            $passwordHash = Hash::make($password);

            $at('本人の行をロックして確かめ直す');

            return DB::transaction(function () use ($at, $found, $verified, $passwordHash): User {
                $user = User::query()->whereKey($found?->id)->lockForUpdate()->first(['id', 'email']);
                if ($user === null || PasswordResetRules::usableHash($user) !== $verified) {
                    throw new UnusableResetLinkException;
                }

                $at('パスワードを保存する');
                $user->password = $passwordHash;
                $user->save();
                $at('リンクを消す');
                Password::deleteToken($user);
                $at('通知を受け取る端末の登録を消す');
                PushSubscription::query()->where('user_id', $user->id)->delete();
                $at('記録する');
                PasswordResetEvent::record($user, PasswordResetEventType::Completed);
                $at('確定する');

                return $user;
            });
        });
    }
}
