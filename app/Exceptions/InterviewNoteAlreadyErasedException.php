<?php

namespace App\Exceptions;

use DomainException;

/**
 * もう本文を消してある面談メモを、もう一度消そうとしたときの例外（ExecPlan 029 U3。access-control-and-roles.md「6.11」）。
 * 文は画面にそのまま出せる。投げたとき DB は何も変わっていない
 */
final class InterviewNoteAlreadyErasedException extends DomainException
{
    public const MESSAGE = 'この面談メモの本文は、もう消してあります。最初に消した人と日時は、下の「面談メモ」に出ています。';

    public static function make(): self
    {
        return new self(self::MESSAGE);
    }
}
