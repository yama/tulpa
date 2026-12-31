<?php

namespace App\View;

use App\Services\LinkIssuance;
use SensitiveParameter;

/**
 * リンクを受け取った人が、ログイン無しで開く画面（書く・送った後・使えないリンク）の応答のヘッダー（ExecPlan 036 U2。
 * access-control-and-roles.md「6.18」）。端末に残させず、外のサイトへ URL を渡さず、埋め込ませず、検索エンジンに載せさせない。
 * 検索エンジンへの指定は、robots.txt に書くとこの指定が読まれなくなるので、応答のヘッダーだけで行う
 */
final class InterviewSupplementLinkScreen
{
    public const HEADERS = [...SecretUrlScreen::HEADERS, ...FrameDenial::HEADERS, 'X-Robots-Tag' => 'noindex, nofollow'];

    /**
     * 人に渡すリンクと、書く画面の URL。直前の入力の持ち主としても使うので、どこでもここから作る
     */
    public static function url(LinkIssuance $links, #[SensitiveParameter] string $token): string
    {
        return $links->url('interview-supplement-links.show', ['token' => $token]);
    }
}
