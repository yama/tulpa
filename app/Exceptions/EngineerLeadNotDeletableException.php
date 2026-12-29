<?php

namespace App\Exceptions;

use DomainException;

/**
 * 見込みエンジニアを消せないときの例外（正式登録済み・招待中・ほかの記録から指されている。ExecPlan 028 U4。access-control-and-roles.md「6.10」）。
 * 文は日本語で、画面にそのまま出せる。氏名とメールアドレスは入れない。投げたとき DB は何も変わっていない
 */
final class EngineerLeadNotDeletableException extends DomainException {}
