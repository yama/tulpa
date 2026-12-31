<?php

namespace App\Services;

use SensitiveParameter;

/**
 * プッシュ通知の鍵（送信の鍵と、端末の鍵）の書き方。base64url で、末尾の = は付けない（ExecPlan 037 U1・U2）
 */
final class Base64Url
{
    /**
     * $bytes バイトの値なら、戻したもの。違えば null。
     *
     * 戻してから書き直し、元と同じになるものだけを通す（+ / = や空白の混じったものと、同じ値の別の綴りを断る）
     */
    public static function decode(#[SensitiveParameter] mixed $value, int $bytes): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded !== false && strlen($decoded) === $bytes && self::encode($decoded) === $value ? $decoded : null;
    }

    public static function encode(#[SensitiveParameter] string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
