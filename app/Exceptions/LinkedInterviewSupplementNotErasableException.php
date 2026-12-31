<?php

namespace App\Exceptions;

use DomainException;

/**
 * リンクから届いた面談の補足の本文を、担当者が消せないときの例外（ExecPlan 036 U4。App\Actions\EraseLinkedInterviewSupplement）。
 * 文は日本語で、画面にそのまま出せる。投げたとき DB は何も変わっていない
 */
final class LinkedInterviewSupplementNotErasableException extends DomainException
{
    public const REGISTERED = 'この見込みエンジニアは正式登録済みなので、リンクから届いた文の本文は消せません。';

    public const ALREADY_ERASED = 'この補足の本文は、もう消してあります。最初に消した人と日時は、下の「本人の補足」に出ています。';
}
