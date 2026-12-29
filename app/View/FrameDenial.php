<?php

namespace App\View;

/**
 * ほかのサイトのページへの埋め込みを拒否する応答のヘッダー（ExecPlan 028 U2）。登録フォームの画面に付ける。
 * 別のサイトが自分のフォームに見せかけて、同意の印や送信を押させることを防ぐ。X-Frame-Options は、frame-ancestors を読まない古いブラウザのため
 */
final class FrameDenial
{
    public const HEADERS = [
        'X-Frame-Options' => 'DENY',
        'Content-Security-Policy' => "frame-ancestors 'none'",
    ];
}
