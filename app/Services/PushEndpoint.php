<?php

namespace App\Services;

use GuzzleHttp\Psr7\Uri;
use SensitiveParameter;

/**
 * プッシュ通知を送ってよい配信先の URL か（ExecPlan 037 U2。access-control-and-roles.md「6.19」、open-questions.md「7.33」）。登録のときと、送る直前に見る。
 *
 * 利用者の送った URL をサーバーが呼び出すので、許すものだけを、1つの文字列として数え上げる。parse_url は使わない（読み方が HTTP クライアントとずれると、
 * 検査を抜けるため）。直して通すことはしないので、通った文字列をそのまま保存し、そのまま通信に使う
 */
final class PushEndpoint
{
    public const MAX_LENGTH = 2048;

    /** Google の配信元と、push.apple.com の下のホストだけ。小文字で書いた名前だけで、ポート・利用者名は書けない */
    private const HOST = '(?:fcm\.googleapis\.com|(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.){1,5}push\.apple\.com)';

    /** パスとクエリに使える文字（RFC 3986）。断片（#）・空白・制御文字・\ ・ASCII でない文字は入らない */
    private const REST = '(?:[A-Za-z0-9._~!$&\'()*+,;=:@\/?-]|%[0-9A-Fa-f]{2})*+';

    /** . と .. の区切り。HTTP クライアントが URL を縮めて、検査した文字列と違う URL を呼ぶことがある */
    private const DOT_SEGMENT = '\/(?:\.|%2[Ee]){1,2}(?:[\/?]|\z)';

    public static function isAllowed(#[SensitiveParameter] string $url): bool
    {
        return strlen($url) <= self::MAX_LENGTH
            && preg_match('/\Ahttps:\/\/'.self::HOST.'\/'.self::REST.'\z/', $url) === 1
            && preg_match('/'.self::DOT_SEGMENT.'/', $url) !== 1
            // HTTP クライアントが書き換える書き方（空のクエリなど）。上の検査の後なので、読み方のずれは残らない
            && (string) new Uri($url) === $url;
    }

    /**
     * 断った URL の、ログに残してよいホスト名。パス・クエリ・利用者名は含まない。ホスト名と読めなければ、そのことだけ
     */
    public static function hostForLog(#[SensitiveParameter] string $url): string
    {
        $isRead = preg_match('/\Ahttps?:\/\/(?:[^\/?#\\\\@]*@)?([A-Za-z0-9.-]{1,253})(?=[:\/?#\\\\]|\z)/', $url, $matches) === 1;

        return $isRead ? strtolower($matches[1]) : '（ホスト名を読めない）';
    }
}
