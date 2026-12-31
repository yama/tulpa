<?php

namespace App\Exceptions;

use PDOException;
use RuntimeException;

/**
 * 端末の登録を保存できなかったときの例外（ExecPlan 037 U2）。
 * 元の例外の文には配信先の URL と端末の鍵が入り、previous に入れてもログに出るので、元の例外は渡さず、状態の番号だけを持つ
 */
final class PushSubscriptionNotSavedException extends RuntimeException
{
    public static function from(PDOException $exception): self
    {
        return new self('通知を受け取る端末を保存できなかった（SQLSTATE: '.$exception->getCode().'）');
    }
}
