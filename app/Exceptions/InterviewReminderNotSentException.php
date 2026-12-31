<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 面談のリマインダーを、送ろうとせずに断ったときの例外（ExecPlan 038 U1）。記録は増えていない。文は、断られた人の画面にそのまま出す
 */
final class InterviewReminderNotSentException extends RuntimeException {}
