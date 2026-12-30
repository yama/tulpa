<?php

namespace App\View;

/**
 * URL に秘密の値（登録リンク・再設定リンクの値）が入る画面の応答のヘッダー。
 * 端末と途中のキャッシュに残さず、外のサイトへ URL を渡さない
 */
final class SecretUrlScreen
{
    public const HEADERS = ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'same-origin'];
}
