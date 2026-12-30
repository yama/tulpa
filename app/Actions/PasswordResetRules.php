<?php

namespace App\Actions;

use App\Enums\PasswordResetEventType;
use App\Exceptions\PasswordResetFailedException;
use App\Exceptions\UnusableResetLinkException;
use App\Models\PasswordResetEvent;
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

    /** 同じ人へ、メールで送るリンクを出すのは、1時間にこの数まで（送れなかった分も数える） */
    public const MAILS_PER_HOUR = 5;

    /** リンクを出してから、メールで送る次のリンクを出すまでの間隔（秒） */
    private const MAIL_INTERVAL_SECONDS = 60;

    /**
     * 今の設定では再設定を使えない理由と直し方。使えるなら null。端末とログに出す
     */
    public static function refusal(): ?string
    {
        return match (self::wrongSetting()) {
            'HASH_DRIVER' => 'パスワードの再設定は、ハッシュの方式が bcrypt のときだけ使える。.env の HASH_DRIVER を bcrypt にする',
            'BCRYPT_ROUNDS' => 'ハッシュの重さが数でないので、パスワードの再設定を使えない。.env の BCRYPT_ROUNDS を数にする',
            null => null,
        };
    }

    /**
     * 同じ理由を、オーナーの画面に出す文にしたもの（LinkIssuance の理由と同じ調子）
     */
    public static function screenRefusal(): ?string
    {
        return match (self::wrongSetting()) {
            'HASH_DRIVER' => 'ハッシュの方式が bcrypt でないので、リンクを出せません。Tulpa を導入した人が、.env の HASH_DRIVER を bcrypt に直すと、出せるようになります。',
            'BCRYPT_ROUNDS' => 'ハッシュの重さが数でないので、リンクを出せません。Tulpa を導入した人が、.env の BCRYPT_ROUNDS を数に直すと、出せるようになります。',
            null => null,
        };
    }

    /**
     * 再設定を使えなくしている .env の項目。照合の重さをそろえられるのは bcrypt だけなので、ほかの方式では、登録のある人だけが動く形にせず、誰でも断る
     *
     * @return 'HASH_DRIVER'|'BCRYPT_ROUNDS'|null
     */
    private static function wrongSetting(): ?string
    {
        return match (true) {
            Hash::getDefaultDriver() !== 'bcrypt' => 'HASH_DRIVER',
            self::rounds() === null => 'BCRYPT_ROUNDS',
            default => null,
        };
    }

    /**
     * @throws PasswordResetFailedException 今の設定では使えない
     */
    public static function assertUsable(): void
    {
        $refusal = self::refusal();
        if ($refusal !== null) {
            throw PasswordResetFailedException::misconfigured($refusal);
        }
    }

    /**
     * この人へ、メールで送るリンクを今出してよいか。本人の行をロックした後に呼ぶ（同時の2つの要求が、どちらも通らないように）。
     * 間隔は、オーナーと端末が出したリンクからも数える（出してすぐ、第三者の依頼で無効にならないように。open-questions.md「2.12」）
     */
    public static function canMail(User $user): bool
    {
        $now = CarbonImmutable::now();
        $events = fn () => PasswordResetEvent::query()->where('user_id', $user->id);

        return $events()->whereIn('type', [PasswordResetEventType::LinkIssued, PasswordResetEventType::LinkRequested])
            ->where('occurred_at', '>', $now->subSeconds(self::MAIL_INTERVAL_SECONDS))->doesntExist()
            && $events()->where('type', PasswordResetEventType::LinkRequested)
                ->where('occurred_at', '>=', $now->subHour())->count() < self::MAILS_PER_HOUR;
    }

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

    /**
     * リンクを使える分数
     */
    public static function validMinutes(): int
    {
        return config()->integer('auth.passwords.users.expire');
    }

    /**
     * 使えるリンクが無いときに照合する、今の重さ（BCRYPT_ROUNDS）のハッシュ。作るのにハッシュの計算は要らない
     */
    private static function standInHash(): string
    {
        self::assertUsable();

        return sprintf('$2y$%02d$%s', self::rounds(), self::STAND_IN_DIGEST);
    }

    private static function rounds(): ?int
    {
        // .env の値は文字列で届く
        $rounds = config('hashing.bcrypt.rounds');

        return is_numeric($rounds) ? (int) $rounds : null;
    }
}
