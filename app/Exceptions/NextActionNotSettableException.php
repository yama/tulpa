<?php

namespace App\Exceptions;

use DomainException;

/**
 * 正式登録済みの見込みに、次のアクション期日を新しく入れるか、別の日に変えようとしたときの例外（ExecPlan 029 U2。
 * access-control-and-roles.md「6.11」）。文は画面にそのまま出せる。投げたとき DB は何も変わっていない
 */
final class NextActionNotSettableException extends DomainException
{
    public static function registered(): self
    {
        return new self('正式登録済みなので、次のアクション期日は、入れることも変えることもできません。前から入っている期日を空にすることはできます。今回の操作は反映していません。');
    }
}
