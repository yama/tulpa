<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 本番以外で外へ送りうるメーラーを使おうとしたときと、デモの間にメールを送ろうとしたときの例外（App\Services\OutboundMailManager）。
 * 送信の仕組みを作る前に投げるので、接続もプロセスの起動も起きていない
 */
final class OutboundMailBlockedException extends RuntimeException
{
    public const MESSAGE = '本番（.env の APP_ENV が production）以外では、メールを外へ送りません。.env の MAIL_MAILER を log にすると、本文がログ（storage/logs）に出ます。';

    public function __construct(string $message = self::MESSAGE)
    {
        parent::__construct($message);
    }
}
