<?php

namespace App\Exceptions;

use DomainException;

/**
 * 再発行か取り消しをしようとした招待が、もう無いときの例外（登録が済んだか、取り消された。access-control-and-roles.md「6.7」）。
 * 文は日本語で、画面にそのまま出せる。投げたとき DB は何も変わっていない
 */
final class InvitationGoneException extends DomainException
{
    public function __construct()
    {
        parent::__construct('この招待はもうありません。登録が済んだか、取り消されています。');
    }
}
