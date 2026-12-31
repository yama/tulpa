<?php

namespace App\Http\Controllers;

use App\Actions\InterviewSupplementLinkRules;
use App\Actions\SendInterviewSupplement;
use App\Http\Requests\SendInterviewSupplementRequest;
use App\Services\EngineerRegistrationSettings;
use App\Services\LinkIssuance;
use App\View\InterviewSupplementLinkScreen;
use App\View\OldInputScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use SensitiveParameter;

/**
 * 正式登録の前の人が、渡されたリンクから面談の補足を書いて送る（ExecPlan 036 U2。access-control-and-roles.md「6.18」）。ログインは要らない。
 *
 * - 使えないリンクは、どこでも UnusableInterviewSupplementLinkException が同じ画面を返す
 * - 画面の文は、どの見込みのリンクでも同じにする。ビューには、リンクの行も見込みも渡さない
 * - 開いただけでは、通数は減らない
 * - 送った後の画面は、URL にリンクの値の無い別の画面にする（InterviewSupplementReceivedController）。本番では、画面の URL を APP_URL から作る（LinkIssuance::url）
 */
final class InterviewSupplementLinkController extends Controller
{
    public function show(Request $request, InterviewSupplementLinkRules $rules, EngineerRegistrationSettings $settings, LinkIssuance $links, #[SensitiveParameter] string $token): Response
    {
        $rules->usable($token);
        OldInputScreen::keepOnlyFor($request, InterviewSupplementLinkScreen::url($links, $token));

        return response()->view('interview-supplement-links.show', [
            'settings' => $settings,
            'action' => $links->url('interview-supplement-links.store', ['token' => $token]),
        ], headers: InterviewSupplementLinkScreen::HEADERS);
    }

    public function store(SendInterviewSupplementRequest $request, SendInterviewSupplement $send, LinkIssuance $links, #[SensitiveParameter] string $token): RedirectResponse
    {
        $send->handle($token, $request->supplementContent());

        return redirect()->to($links->url('interview-supplement-links.received', []))->with(InterviewSupplementReceivedController::RECEIVED, true);
    }
}
