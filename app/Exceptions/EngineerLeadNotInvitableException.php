<?php

namespace App\Exceptions;

use DomainException;

/**
 * 選んだ見込みエンジニアを招待できないときの例外（正式登録済みか招待中。access-control-and-roles.md「6.7」）。
 * 入力を直しても招待できないので、メールアドレスで断る InvitationRefusedException と分ける。
 * 文は日本語で、画面にそのまま出せる。投げたとき DB は何も変わっていない
 */
final class EngineerLeadNotInvitableException extends DomainException {}
