<?php

namespace App\View;

/**
 * リンクを受け取った人が、ログイン無しで開く画面（書く・送った後・使えないリンク）の応答のヘッダー（ExecPlan 036 U2。
 * access-control-and-roles.md「6.18」）。端末に残させず、外のサイトへ URL を渡さず、埋め込ませず、検索エンジンに載せさせない。
 * 検索エンジンへの指定は、robots.txt に書くとこの指定が読まれなくなるので、応答のヘッダーだけで行う
 */
final class InterviewSupplementLinkScreen
{
    public const HEADERS = [...SecretUrlScreen::HEADERS, ...FrameDenial::HEADERS, 'X-Robots-Tag' => 'noindex, nofollow'];
}
