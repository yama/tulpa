<?php

namespace App\Actions;

use App\Enums\PasswordResetEventType;
use App\Exceptions\LinkNotIssuableException;
use App\Exceptions\PasswordResetFailedException;
use App\Models\PasswordResetEvent;
use App\Models\User;
use App\Services\LinkIssuance;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use SensitiveParameter;

/**
 * 再設定リンクを出す（ExecPlan 026 U1・U3・U4。access-control-and-roles.md「6.9」）。出し方ごとに入口を分け、作る処理は1つにする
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

        return $this->issue(self::byEmail($email), PasswordResetEventType::LinkIssued, $this->links->url(...), fn (): bool => true);
    }

    /**
     * オーナーが、画面で代わりに出す。誰に出してよいかは、呼ぶ側が先に確かめる（UserPolicy）
     *
     * 応答の画面を読み込み直すと同じ送信がもう一度届き、渡したばかりのリンクが無効になる。それを防ぐため、画面が見せた、代わりに出した最後の記録
     * （$version。PasswordResetEvent::lastIssuedId()）が今と違えば、何も変えない。メールで頼まれた分は含めないので、その直後でも出せる
     *
     * @return IssuedPasswordResetLink|null 画面を開いた後に、代わりのリンクが既に出ていたら null
     *
     * @throws LinkNotIssuableException 画面からは出せない設定
     */
    public function forOwner(User $target, User $owner, int $version): ?IssuedPasswordResetLink
    {
        $refusal = $this->screenRefusal();
        if ($refusal !== null) {
            throw new LinkNotIssuableException($refusal);
        }

        return $this->issue(
            User::query()->whereKey($target->id),
            PasswordResetEventType::LinkIssued,
            $this->links->url(...),
            fn (User $user): bool => PasswordResetEvent::lastIssuedId($user) === $version,
            $owner,
        );
    }

    /**
     * 画面から出せない理由と直し方。出せるなら null（画面は、操作の前にこれを見せる）
     */
    public function screenRefusal(): ?string
    {
        return $this->links->localhostRefusal() ?? $this->links->refusal() ?? PasswordResetRules::screenRefusal();
    }

    /**
     * 本人が頼んだ、メールで送るリンクを出す。送れる設定かは、呼ぶ側が先に確かめる（MailSettings）
     *
     * @return IssuedPasswordResetLink|null 登録の無いメールアドレスか、間隔と上限のために今は送らないなら null
     */
    public function forMail(#[SensitiveParameter] string $email): ?IssuedPasswordResetLink
    {
        return $this->issue(self::byEmail($email), PasswordResetEventType::LinkRequested, $this->links->publicUrl(...), PasswordResetRules::canMail(...));
    }

    /**
     * @return Builder<User>
     */
    private static function byEmail(#[SensitiveParameter] string $email): Builder
    {
        return User::query()->where('email', $email);
    }

    /**
     * @param  Builder<User>  $who
     * @param  Closure(string, array<string, string>): string  $url
     * @param  Closure(User): bool  $mayIssue  今出してよいか。本人の行をロックした後に呼ぶ（同時の2つの要求が、どちらも通らないように）
     * @param  User|null  $issuedBy  画面で代わりに出した人
     */
    private function issue(Builder $who, PasswordResetEventType $type, Closure $url, Closure $mayIssue, ?User $issuedBy = null): ?IssuedPasswordResetLink
    {
        return PasswordResetFailedException::guard(function (Closure $at) use ($who, $type, $url, $mayIssue, $issuedBy): ?IssuedPasswordResetLink {
            // 登録を調べる前に断る（失敗したことから、登録の有無が分からないように）
            PasswordResetRules::assertUsable();
            $at('人を探す');
            $found = $who->first(['id']);
            if ($found === null) {
                return null;
            }

            $expiresAt = PasswordResetRules::newExpiry();
            $at('本人の行をロックする');
            [$user, $token] = DB::transaction(function () use ($at, $found, $type, $mayIssue, $issuedBy): array {
                $at('本人の行をロックする'); // やり直しでは、ここから始まる
                $user = User::query()->whereKey($found->id)->lockForUpdate()->firstOrFail(['id', 'email']);
                $at('出してよいかを確かめる');
                if (! $mayIssue($user)) {
                    return [$user, null];
                }
                $at('リンクを作る');
                $token = Password::createToken($user);
                $at('記録する');
                PasswordResetEvent::record($user, $type, $issuedBy);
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
