<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 受付完了メールを、送ろうとせずに断ったときの例外（ExecPlan 033 U3）。記録は増えていない。文は、断られた人の画面にそのまま出す
 */
final class AcknowledgementNotResentException extends RuntimeException {}
