<?php

namespace App\Actions;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * デモを始める・リセットする処理の、思わぬ失敗の記録（ExecPlan 040 U1）。QueryException の文には、入れようとした値（パスワードのハッシュなど）が入るので、
 * DB が返した元の文だけを残す
 */
final class DemoFailure
{
    public static function log(string $message, Throwable $exception): void
    {
        $cause = $exception instanceof QueryException ? $exception->getPrevious() ?? $exception : $exception;

        Log::error($message, [
            'exception' => $exception::class,
            'cause' => $cause instanceof QueryException ? $cause->getCode() : $cause->getMessage(),
            'at' => $cause->getFile().':'.$cause->getLine(),
        ]);
    }
}
