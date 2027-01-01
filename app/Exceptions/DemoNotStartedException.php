<?php

namespace App\Exceptions;

use DomainException;

/**
 * デモを始められないときの例外（ExecPlan 040 U1。access-control-and-roles.md「6.21」）。文は日本語で、画面にそのまま出せる。
 * 投げたとき DB は何も変わっていない
 */
final class DemoNotStartedException extends DomainException
{
    /**
     * @param  bool  $isRunning  既にデモ中なので、始めなかった
     */
    public function __construct(string $message, public readonly bool $isRunning = false)
    {
        parent::__construct($message);
    }
}
