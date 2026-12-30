<?php

namespace App\Exceptions;

use App\Enums\MailFailureKind;
use App\Services\MailSecrets;
use App\Services\SmtpEncryption;
use Closure;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * メールを送れなかったときの例外（ExecPlan 026 U2）。
 *
 * SMTP の例外の文には宛先と送信サーバーの応答が、トレースの引数には認証の値と再設定リンクが入りうる。previous に入れてもログに出るので、
 * 元の例外は渡さない。例外の文は種類と番号だけで、ログに出てよい
 */
final class MailSendFailedException extends RuntimeException
{
    /**
     * @param  int|null  $number  SMTP の応答コード（無ければ null）
     * @param  class-string  $type  元の例外の種類
     * @param  string  $detail  導入者が原因を調べるための理由。宛先が入りうるので、端末に出すだけにし、ログ・DB・画面には残さない
     */
    private function __construct(
        public readonly MailFailureKind $kind,
        public readonly ?int $number,
        string $type,
        public readonly string $detail,
    ) {
        parent::__construct(sprintf('メールの送信に失敗した（%s、番号: %s）', $type, $number ?? 'なし'));
    }

    /**
     * メールを送る処理を実行し、その戻り値を返す。どの失敗も、値を持たないこの例外に替える
     *
     * @template T
     *
     * @param  Closure(): T  $send
     * @return T
     */
    public static function guard(Closure $send): mixed
    {
        try {
            return $send();
        } catch (Throwable $exception) {
            $exception = SmtpEncryption::cause($exception);

            throw new self(self::kindOf($exception), self::numberOf($exception), $exception::class, MailSecrets::redact($exception->getMessage()));
        }
    }

    public static function kindOf(Throwable $exception): MailFailureKind
    {
        $exception = SmtpEncryption::cause($exception);

        return match (true) {
            SmtpEncryption::isFailure($exception) => MailFailureKind::Unencrypted,
            self::numberOf($exception) !== null => MailFailureKind::Refused,
            $exception instanceof TransportExceptionInterface => MailFailureKind::Undelivered,
            default => MailFailureKind::Error,
        };
    }

    private static function numberOf(Throwable $exception): ?int
    {
        $code = $exception->getCode();

        return $exception instanceof TransportExceptionInterface && is_int($code) && $code >= 100 && $code <= 999 ? $code : null;
    }
}
