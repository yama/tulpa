<?php

namespace App\Actions;

use App\Enums\PasswordResetEventType;
use App\Exceptions\PasswordResetFailedException;
use App\Exceptions\UnusableResetLinkException;
use App\Models\PasswordResetEvent;
use App\Models\User;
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
 * - パスワード・リンクの消し込み・記録は一緒に成り立つ。どれかに失敗したら、どれも元のまま残る
 */
final class ResetPassword
{
    /**
     * @throws UnusableResetLinkException リンクとメールアドレスの組が使えない
     */
    public function handle(#[SensitiveParameter] string $token, #[SensitiveParameter] string $email, #[SensitiveParameter] string $password): void
    {
        PasswordResetFailedException::guard(function () use ($token, $email, $password): void {
            $found = User::query()->where('email', $email)->first(['id', 'email']);
            $verified = PasswordResetRules::verify($found, $token);

            // 時間のかかるハッシュは、ロックの前に済ませる
            $passwordHash = Hash::make($password);

            DB::transaction(function () use ($found, $verified, $passwordHash): void {
                $user = User::query()->whereKey($found?->id)->lockForUpdate()->first(['id', 'email']);
                if ($user === null || PasswordResetRules::usableHash($user) !== $verified) {
                    throw new UnusableResetLinkException;
                }

                $user->password = $passwordHash;
                $user->save();
                Password::broker()->deleteToken($user);
                PasswordResetEvent::record($user, PasswordResetEventType::Completed);
            });
        });
    }
}
