<?php

namespace App\Actions;

use App\Enums\PasswordResetEventType;
use App\Exceptions\LinkNotIssuableException;
use App\Exceptions\PasswordResetFailedException;
use App\Models\PasswordResetEvent;
use App\Models\User;
use App\Services\LinkIssuance;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use SensitiveParameter;

/**
 * サーバーの端末から、再設定リンクを出す（ExecPlan 026 U1。access-control-and-roles.md「6.9」）。誰のリンクも出せる
 *
 * - 前に出したリンクは使えなくなる。出したことを記録し、記録できなければ、前のリンクが使えるまま残る
 * - ホストが localhost の本番では出さない。http:// の本番では出すので、注意は呼ぶ側が伝える（LinkIssuance::refusal）
 * - 本人の行をロックしてから書く（ResetPassword と同じ順）。違う人の分が同時に出ると、password_reset_tokens の索引の隙間を
 *   待ち合ってデッドロックになりうるので、やり直す
 */
final class IssuePasswordResetLink
{
    private const ATTEMPTS = 3;

    public function __construct(private readonly LinkIssuance $links) {}

    /**
     * @return IssuedPasswordResetLink|null 登録の無いメールアドレスなら null
     *
     * @throws LinkNotIssuableException APP_URL のホストが localhost の本番
     */
    public function handle(#[SensitiveParameter] string $email): ?IssuedPasswordResetLink
    {
        $this->links->assertNotLocalhost();

        return PasswordResetFailedException::guard(function (Closure $at) use ($email): ?IssuedPasswordResetLink {
            $at('人を探す');
            $found = User::query()->where('email', $email)->first(['id']);
            if ($found === null) {
                return null;
            }

            $expiresAt = PasswordResetRules::newExpiry();
            $at('本人の行をロックする');
            $token = DB::transaction(function () use ($at, $found): string {
                $at('本人の行をロックする'); // やり直しでは、ここから始まる
                $user = User::query()->whereKey($found->id)->lockForUpdate()->firstOrFail(['id', 'email']);
                $at('リンクを作る');
                $token = Password::createToken($user);
                $at('記録する');
                PasswordResetEvent::record($user, PasswordResetEventType::LinkIssued);
                $at('確定する');

                return $token;
            }, self::ATTEMPTS);

            $at('リンクの URL を作る');

            return new IssuedPasswordResetLink($this->links->url('password.reset', ['token' => $token]), $expiresAt);
        });
    }
}
