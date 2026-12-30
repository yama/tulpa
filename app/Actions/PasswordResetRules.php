<?php

namespace App\Actions;

use App\Exceptions\PasswordResetFailedException;
use App\Exceptions\UnusableResetLinkException;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

/**
 * 再設定リンクの値と期限の規則（ExecPlan 026 U1。access-control-and-roles.md「6.9」、open-questions.md「2.12」）。
 *
 * リンクを作る・消すのは Laravel 標準の仕組み（パスワードのブローカーと password_reset_tokens の表）で、期限も config/auth.php の値を使う。
 * 確かめるのは標準の処理に任せず、ここで行う。標準は、使えるリンクの行があるときだけハッシュを照合するので、時間から登録の有無が分かり、
 * ロックもしないので、同じリンクで2回決め直せるため
 */
final class PasswordResetRules
{
    /** ブローカーが作る値の形（SHA-256 の16進の64文字） */
    private const TOKEN_PATTERN = '/\A[0-9a-f]{64}\z/';

    /** どの値とも合わない、bcrypt のハッシュの塩と本体（形だけを満たす53文字） */
    private const STAND_IN_DIGEST = '.....................................................';

    /**
     * 今、出した場合の期限。この時刻ちょうどまで使える
     */
    public static function newExpiry(): CarbonImmutable
    {
        return CarbonImmutable::now()->addMinutes(self::validMinutes());
    }

    /**
     * リンクの値が、その人の使えるリンクのものかを確かめ、保存されているハッシュを返す。
     * 人がいない・使えるリンクが無いときも含め、どの場合も、同じ重さのハッシュの照合をちょうど1回行う
     *
     * @throws UnusableResetLinkException 使えない（理由は分けない）
     * @throws PasswordResetFailedException ハッシュの設定が合わない（登録の有無によらない）
     */
    public static function verify(?User $user, #[SensitiveParameter] string $token): string
    {
        $standIn = self::standInHash();
        $stored = $user === null ? null : self::usableHash($user);
        $matches = Hash::check($token, $stored ?? $standIn);

        // bcrypt は72バイトより後と NUL より後を見ないので、値の形も確かめる
        if ($stored === null || ! $matches || preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            throw new UnusableResetLinkException;
        }

        return $stored;
    }

    /**
     * その人の、期限の切れていないリンクのハッシュ（無ければ null）。ハッシュの照合はしない
     */
    public static function usableHash(User $user): ?string
    {
        $row = DB::table(config()->string('auth.passwords.users.table'))
            ->where('email', $user->getEmailForPasswordReset())
            // created_at も、比べる値も、DB へは秒までの形で渡る（期限の時刻の1秒間は使える）
            ->where('created_at', '>=', CarbonImmutable::now()->subMinutes(self::validMinutes()))
            ->first(['token']);

        return is_string($row?->token) ? $row->token : null;
    }

    private static function validMinutes(): int
    {
        return config()->integer('auth.passwords.users.expire');
    }

    /**
     * 使えるリンクが無いときに照合する、今の重さ（BCRYPT_ROUNDS）のハッシュ。作るのにハッシュの計算は要らない
     */
    private static function standInHash(): string
    {
        // bcrypt でない設定では重さをそろえられない。登録のある人だけが動く形にせず、誰でも失敗にする
        if (Hash::getDefaultDriver() !== 'bcrypt') {
            throw PasswordResetFailedException::misconfigured('パスワードの再設定は、ハッシュの方式が bcrypt のときだけ使える。.env の HASH_DRIVER を bcrypt にする');
        }

        // .env の値は文字列で届く
        $rounds = config('hashing.bcrypt.rounds');
        if (! is_numeric($rounds)) {
            throw PasswordResetFailedException::misconfigured('ハッシュの重さが数でないので、パスワードの再設定を使えない。.env の BCRYPT_ROUNDS を数にする');
        }

        return sprintf('$2y$%02d$%s', (int) $rounds, self::STAND_IN_DIGEST);
    }
}
