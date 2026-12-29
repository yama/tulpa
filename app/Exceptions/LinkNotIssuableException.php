<?php

namespace App\Exceptions;

use DomainException;

/**
 * 本番の URL が HTTPS でなく、登録リンクなどを出せないときの例外（App\Services\LinkIssuance）。
 * 文は日本語で、画面にそのまま出せる。投げたとき DB は何も変わっていない
 */
final class LinkNotIssuableException extends DomainException {}
