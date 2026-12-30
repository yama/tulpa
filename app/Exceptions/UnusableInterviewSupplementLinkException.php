<?php

namespace App\Exceptions;

use App\View\InterviewSupplementLinkScreen;
use DomainException;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Response;

/**
 * 面談の補足を書くリンクが使えないときの例外（ExecPlan 036 U2。access-control-and-roles.md「6.18」）。
 *
 * 理由を持たず、応答もここで1つに決める。開いたとき・送ったとき・ほかの操作と重なったときのどこで投げても、同じ画面になる。
 * でたらめなリンクでログが増えないよう、記録しない（UnusableInvitationException と同じ）
 */
final class UnusableInterviewSupplementLinkException extends DomainException implements ShouldntReport
{
    public function render(): Response
    {
        return response()->view('interview-supplement-links.unusable', status: 404, headers: InterviewSupplementLinkScreen::HEADERS);
    }
}
