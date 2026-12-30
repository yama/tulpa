<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Artisan;
use RuntimeException;

/**
 * サーバーの端末のコマンドで再設定リンクを出す（ExecPlan 026 U1）
 */
final class ResetLink
{
    public const COMMAND = 'tulpa:password-reset-link';

    /**
     * 出したリンクのパス（/reset-password/…）
     */
    public static function path(string $email): string
    {
        if (Artisan::call(self::COMMAND, ['email' => $email]) !== 0
            || preg_match('~^https?://[^/\s]+(/reset-password/[0-9a-f]{64})$~m', Artisan::output(), $matches) !== 1) {
            throw new RuntimeException('再設定リンクを出せなかった');
        }

        return $matches[1];
    }

    /**
     * リンクのパスから、リンクの元の値
     */
    public static function token(string $path): string
    {
        return substr($path, -64);
    }
}
