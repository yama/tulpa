<?php

namespace App\Exceptions;

use DomainException;

/**
 * 招待を作れないときの例外（登録済み・招待中のメールアドレスなど。access-control-and-roles.md「6.7」）。
 * 文は日本語で、画面にそのまま出せる。投げたとき DB は何も変わっていない
 */
final class InvitationRefusedException extends DomainException {}
