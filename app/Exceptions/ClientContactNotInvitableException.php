<?php

namespace App\Exceptions;

use DomainException;

/**
 * 選んだクライアント担当者を招待できないときの例外（登録済み・無効・招待中。access-control-and-roles.md「6.8」）。
 * 入力を直しても招待できないので、メールアドレスで断る InvitationRefusedException と分ける。
 * 文は日本語で、画面にそのまま出せる。投げたとき DB は何も変わっていない
 */
final class ClientContactNotInvitableException extends DomainException {}
