<?php

namespace App\Services;

use App\Exceptions\MailSendFailedException;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Throwable;

/**
 * failover・roundrobin の中のメーラーの失敗を、値を含まない形でログに残す（ExecPlan 026 U2）。
 * 例外の文とトレースには、宛先・送信サーバーの応答・認証の値が入りうるので、種類と番号だけにする
 */
final class MailFailureLogger extends AbstractLogger
{
    public function __construct(private readonly LoggerInterface $logger) {}

    /**
     * @param  mixed  $level
     * @param  array<array-key, mixed>  $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $exception = $context['exception'] ?? null;
        $exception = $exception instanceof Throwable ? SmtpEncryption::cause($exception) : null;

        $this->logger->log($level, $message, $exception !== null
            ? ['type' => $exception::class, 'code' => $exception->getCode(), 'kind' => MailSendFailedException::kindOf($exception)->name]
            : []);
    }
}
