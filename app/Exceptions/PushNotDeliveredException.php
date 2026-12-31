<?php

namespace App\Exceptions;

use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;

/**
 * 通知の配信先につながらないか、時間内に応答が無かったときの例外（ExecPlan 037 U4）。
 * 元の例外の文には配信先の URL が入り、previous に入れてもログに出るので、元の例外は渡さず、値を持たない
 */
final class PushNotDeliveredException extends RuntimeException implements ClientExceptionInterface
{
    public function __construct()
    {
        parent::__construct('通知の配信先と通信できなかった');
    }
}
