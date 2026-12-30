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
 * 再設定リンクを出す（ExecPlan 026 U1・U3。access-control-and-roles.md「6.9」）。出し方ごとに入口を分け、作る処理は1つにする
 *
 * - 前に出したリンクは使えなくなる。出したことを記録し、記録できなければ、前のリンクが使えるまま残る
 * - ハッシュの設定が合わず、出しても決め直せないときは、何も変えずに断る
 * - 本人の行をロックしてから書く（ResetPassword と同じ順）。同時に頼まれても、間隔と上限はロックの中で数えるので超えない。
 *   違う人の分が同時に出ると、password_reset_tokens の索引の隙間を待ち合ってデッドロックになりうるので、やり直す
 */
final class IssuePasswordResetLink
{
    private const ATTEMPTS = 3;

    public function __construct(private readonly LinkIssuance $links) {}

    /**
     * サーバーの端末から出す。誰のリンクも出せる。http:// の本番でも出すので、注意は呼ぶ側が伝える（LinkIssuance::refusal）
     *
     * @return IssuedPasswordResetLink|null 登録の無いメールアドレスなら null
     *
     * @throws LinkNotIssuableException APP_URL のホストが localhost の本番
     */
    public function handle(#[SensitiveParameter] string $email): ?IssuedPasswordResetLink
    {
        $this->links->assertNotLocalhost();

        return $this->issue($email, PasswordResetEventType::LinkIssued, $this->links->url(...));
    }

    /**
     * 本人が頼んだ、メールで送るリンクを出す。送れる設定かは、呼ぶ側が先に確かめる（MailSettings）
     *
     * @return IssuedPasswordResetLink|null 登録の無いメールアドレスか、間隔と上限のために今は送らないなら null
     */
    public function forMail(#[SensitiveParameter] string $email): ?IssuedPasswordResetLink
    {
        return $this->issue($email, PasswordResetEventType::LinkRequested, $this->links->publicUrl(...));
    }

    /**
     * @param  Closure(string, array<string, string>): string  $url
     */
    private function issue(#[SensitiveParameter] string $email, PasswordResetEventType $type, Closure $url): ?IssuedPasswordResetLink
    {
        return PasswordResetFailedException::guard(function (Closure $at) use ($email, $type, $url): ?IssuedPasswordResetLink {
            // 登録を調べる前に断る（失敗したことから、登録の有無が分からないように）
            PasswordResetRules::assertUsable();
            $at('人を探す');
            $found = User::query()->where('email', $email)->first(['id']);
            if ($found === null) {
                return null;
            }

            $expiresAt = PasswordResetRules::newExpiry();
            $at('本人の行をロックする');
            [$user, $token] = DB::transaction(function () use ($at, $found, $type): array {
                $at('本人の行をロックする'); // やり直しでは、ここから始まる
                $user = User::query()->whereKey($found->id)->lockForUpdate()->firstOrFail(['id', 'email']);
                $at('間隔と上限を確かめる');
                if ($type === PasswordResetEventType::LinkRequested && ! PasswordResetRules::canMail($user)) {
                    return [$user, null];
                }
                $at('リンクを作る');
                $token = Password::createToken($user);
                $at('記録する');
                PasswordResetEvent::record($user, $type);
                $at('確定する');

                return [$user, $token];
            }, self::ATTEMPTS);
            if ($token === null) {
                return null;
            }
            $at('リンクの URL を作る');

            return new IssuedPasswordResetLink($user, $url('password.reset', ['token' => $token]), $expiresAt);
        });
    }
}
