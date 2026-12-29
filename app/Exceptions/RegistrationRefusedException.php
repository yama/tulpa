<?php

namespace App\Exceptions;

use App\Enums\RegistrationRefusal;
use RuntimeException;

/**
 * 登録フォームの送信を、件数の上限か混雑で受け付けなかったときの例外（ExecPlan 028 U2）。投げたとき、見込みエンジニアは増えていない
 */
final class RegistrationRefusedException extends RuntimeException
{
    public function __construct(public readonly RegistrationRefusal $reason)
    {
        parent::__construct($reason->logMessage());
    }
}
