<?php

namespace App\Exceptions;

use DomainException;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Response;

/**
 * 登録リンクが使えないときの例外（access-control-and-roles.md「6.7」）。
 *
 * 理由（期限切れ・使用済み・取り消し・存在しない）を持たず、応答もここで1つに決める。開いたとき・送ったとき・登録が重なったときの
 * どこで投げても、同じ画面になる。でたらめなリンクでログが増えないよう、記録しない
 */
final class UnusableInvitationException extends DomainException implements ShouldntReport
{
    /** 登録リンクの URL を持つ画面のヘッダー。端末と途中のキャッシュに残さず、外のサイトへ URL を渡さない */
    public const HEADERS = ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'same-origin'];

    public function render(): Response
    {
        return response()->view('auth.invitation-unusable', status: 404, headers: self::HEADERS);
    }
}
