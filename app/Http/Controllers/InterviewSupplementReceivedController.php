<?php

namespace App\Http\Controllers;

use App\Actions\InterviewSupplementLinkRules;
use App\Exceptions\UnusableInterviewSupplementLinkException;
use App\Services\EngineerRegistrationSettings;
use App\View\InterviewSupplementLinkScreen;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * リンクから面談の補足を送った後の画面（ExecPlan 036 U2。access-control-and-roles.md「6.18」）。URL にリンクの値を含まない。
 * 送っていない人が直に開いたら、使えないリンクと同じ画面にする。読み込み直しても、送った後の画面のままにする
 */
final class InterviewSupplementReceivedController extends Controller
{
    /** 直前に送ったことを伝えるセッションのキー */
    public const RECEIVED = 'interview_supplement_received';

    public function show(Request $request, InterviewSupplementLinkRules $rules, EngineerRegistrationSettings $settings): Response
    {
        $rules->assertConfigured();
        if (! $request->session()->has(self::RECEIVED)) {
            throw new UnusableInterviewSupplementLinkException;
        }
        $request->session()->keep([self::RECEIVED]);

        return response()->view('interview-supplement-links.received', ['settings' => $settings], headers: InterviewSupplementLinkScreen::HEADERS);
    }
}
