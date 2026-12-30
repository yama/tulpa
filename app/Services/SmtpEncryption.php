<?php

namespace App\Services;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * 送信サーバー（SMTP）との通信の暗号化（open-questions.md「7.31」）。本番では必須で、.env で外せない。
 *
 * 暗号化した通信（つなぐときからの TLS か、STARTTLS）を始められず、証明書を確かめられなければ、認証の値もメールも送らずにやめる。
 * 守りは、OutboundMailManager が、下の設定をいつも有効にして行う。Symfony Mailer は、暗号化が済む前に認証へ進まない（EsmtpTransport）
 */
final class SmtpEncryption
{
    /** auto_tls は STARTTLS を使う、require_tls は暗号化できなければやめる、verify_peer は証明書を確かめる */
    public const OPTIONS = ['auto_tls', 'require_tls', 'verify_peer'];

    private const NOT_OFFERED = 'TLS required but neither TLS or STARTTLS are in use.';

    /** 命令を知らない、作っていないという応答の番号（RFC 5321） */
    private const UNKNOWN_COMMAND = [500, 502, 504];

    private const ALL_FAILED = 'All transports failed.';

    /**
     * 設定に書かれた、暗号化か証明書の確かめを切る項目の名前。空の値は、書いていないのと同じ
     *
     * @param  array<array-key, mixed>  $config  MAIL_URL を解いた後の、メーラーの設定
     * @return list<string>
     */
    public static function disabledOptions(array $config): array
    {
        return array_values(array_filter(self::OPTIONS, function (string $option) use ($config): bool {
            $value = $config[$option] ?? null;

            return $value !== null && $value !== '' && ! filter_var($value, FILTER_VALIDATE_BOOL);
        }));
    }

    /**
     * Symfony Mailer は、暗号化を必須にすると、EHLO の失敗（時間切れ、混雑で断られたなど）も「暗号化されていない」という例外で包む。
     * そのときは、元の失敗を返す。EHLO を知らないと答えた古いサーバーは、暗号化に対応していないので、包んだままにする
     */
    public static function cause(Throwable $exception): Throwable
    {
        $previous = $exception->getPrevious();

        return $exception->getMessage() === self::NOT_OFFERED && $previous !== null && ! in_array($previous->getCode(), self::UNKNOWN_COMMAND, true) ? $previous : $exception;
    }

    /**
     * 暗号化した通信を始められなかった失敗か。Symfony Mailer は種類を分けないので、例外の文と、最後に送った命令で見分ける
     * （守りには使わない。文が変わって見分けられなくなっても、送らないことは変わらない）。failover・roundrobin の「どれも失敗した」は、
     * 中の失敗がまちまちなので当てはめない。中の1つずつの種類は、MailFailureLogger がログに残す
     */
    public static function isFailure(Throwable $exception): bool
    {
        if (! $exception instanceof TransportExceptionInterface) {
            return false;
        }
        $message = $exception->getMessage();
        if ($message === self::ALL_FAILED) {
            return false;
        }
        preg_match_all('/^\[[^\]]*\] > (.*)$/m', $exception->getDebug(), $commands);

        return $message === self::NOT_OFFERED
            || str_starts_with($message, 'Unable to connect with STARTTLS')
            || trim((string) end($commands[1])) === 'STARTTLS'
            // つなぐときからの TLS（465）で、証明書を確かめられないか、相手が TLS を話さない
            || preg_match('/^Connection could not be established with host "ssl:.*stream_socket_client\(\): (SSL|Peer|Failed to enable crypto)/s', $message) === 1;
    }
}
