<?php

namespace App\Exceptions;

use DomainException;

/**
 * もう本文を消してある面談の補足を、もう一度消そうとしたときの例外（ExecPlan 034 U4。access-control-and-roles.md「6.16」）。
 * 文は画面にそのまま出せる。投げたとき DB は何も変わっていない
 */
final class InterviewSupplementAlreadyErasedException extends DomainException
{
    public const MESSAGE = 'この補足の本文は、もう消してあります。最初に消した日時は、下の「面談の補足」に出ています。';

    public static function make(): self
    {
        return new self(self::MESSAGE);
    }
}
