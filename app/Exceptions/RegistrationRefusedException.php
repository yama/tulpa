<?php

namespace App\Exceptions;

use App\Enums\RegistrationRefusal;
use RuntimeException;

/**
 * 登録フォームの送信を、件数の上限・混雑・ファイルの合計の上限（ExecPlan 031 U2）で受け付けなかったときの例外（ExecPlan 028 U2）。投げたとき、見込みエンジニアは増えず、
 * 添えられたファイルも残っていない
 */
final class RegistrationRefusedException extends RuntimeException
{
    public function __construct(public readonly RegistrationRefusal $reason)
    {
        parent::__construct($reason->logMessage());
    }
}
