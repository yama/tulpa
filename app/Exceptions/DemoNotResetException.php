<?php

namespace App\Exceptions;

use DomainException;

/**
 * デモをリセットしなかったときの例外（ExecPlan 040 U1。access-control-and-roles.md「6.21」）。文は日本語で、画面にそのまま出せる。
 * 投げたとき DB は何も変わっていない。ただし isUncertain のときだけは、リセットが済んでいることがある
 */
final class DemoNotResetException extends DomainException
{
    /**
     * @param  bool  $isOver  デモ中でない（既にリセットが済んだか、始めていない）ので、何もしなかった
     * @param  bool  $isUncertain  確定の所で失敗し、済んだかが分からない
     */
    public function __construct(string $message, public readonly bool $isOver = false, public readonly bool $isUncertain = false)
    {
        parent::__construct($message);
    }
}
