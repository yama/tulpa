<?php

namespace Tests\Support;

/**
 * 保存された中身や応答に、日本語が残っていないかを見るための読み方
 */
final class StoredText
{
    /**
     * JSON の \uXXXX の形の文字を、元の文字に戻したもの（入れ子の JSON の、バックスラッシュが重なった形も）。
     * セッションは JSON で保存されるので、戻さないと、日本語が残っていても見つからない
     */
    public static function plain(string $stored): string
    {
        return (string) preg_replace_callback('/(?:\\\\+u[0-9a-f]{4})+/i', function (array $matches): string {
            $decoded = json_decode('"'.preg_replace('/\\\\+u/', '\\u', $matches[0]).'"');

            return is_string($decoded) ? $decoded : $matches[0];
        }, $stored);
    }
}
