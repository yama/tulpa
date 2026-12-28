<?php

namespace App\Exceptions;

use DomainException;

/**
 * 画面を開いた後に、別の画面でスキルシートの内容が変わっていたときの例外（ui-and-screen-design.md「3.1」）。
 * 文は日本語で、画面にそのまま出せる。投げたとき DB は何も変わっていない
 */
final class StaleSkillSheetException extends DomainException {}
